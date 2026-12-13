<?php

namespace CodeAdvisor\Review;

use Closure;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\Utils;
use RuntimeException;

final class AiReview
{
    private const CONCURRENCY = 3;
    private const MAX_DISCOVERY_REQUESTS = 12;
    private const MAX_VERIFICATION_REQUESTS = 8;
    private const QUICK_FOLLOWUPS = 2;
    private const MAX_BATCH_FINDINGS = 200;
    private const QUICK_VERIFICATIONS = 40;
    // Shared managed sync transport limit across AI and security findings.
    private const MAX_RESULT_FINDINGS = 250;
    private const MAX_BATCH_ATTEMPTS = 2;
    private const SEVERITY_ORDER = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];

    private int $requests = 0;
    private int $verificationRequests = 0;
    private int $followups = 0;
    private int $contextPending = 0;
    private array $contextGaps = [];
    private int $inputBytes = 0;
    private int $inputLimit;
    private int $retrievalMs = 0;
    private bool $stopped = false;
    private ?string $error = null;
    private ?string $model = null;
    private array $usage = [];
    private array $references = [];
    private array $historyUsed = [];

    public function __construct(
        private readonly AiReviewer $reviewer,
        private readonly int $deadline,
        private readonly ?Closure $mayReview,
    ) {}

    public function run(
        GitRepository $git,
        string $head,
        ReviewIndex $index,
        array $patches,
        array $result,
        int $budget,
        array $history,
        string $rules,
        ?array &$progress,
    ): array {
        $started = hrtime(true);
        $full = $progress !== null;
        $previous = $progress['ai'] ?? [];
        $this->inputLimit = $budget - ReviewEngine::PROMPT_OVERHEAD;
        $limit = $this->inputLimit - 1; // The final turn's JSON false takes one more byte than true.
        $builder = new ContextBuilder();
        [$batches, $totals] = $builder->batches($patches, $limit);
        if ($full) {
            $plan = hash('sha256', ReviewPrompt::encode([$batches, $totals]));
            if (isset($progress['plan']) && $progress['plan'] !== $plan) {
                throw new RuntimeException('The pinned diff no longer matches the saved review batches.');
            }
            $progress['plan'] = $plan;
        }
        if ($batches === []) {
            $result['stages']['ai'] = 'unavailable';
            $result['errors']['ai'] = 'No eligible text diff fit into the AI review input.';

            return $result;
        }
        $this->usage = $previous['usage'] ?? [];
        $this->model = $previous['model'] ?? null;
        $this->references = $previous['references'] ?? [];
        $this->historyUsed = $previous['historyUsed'] ?? [];
        $this->contextPending = $previous['contextPending'] ?? 0;
        $this->contextGaps = $previous['contextGaps'] ?? [];
        $index->prepare($git);
        $lookup = new ContextLookup($git, $result['base'], $head, $index, $limit);
        $this->retrievalMs = self::elapsed($started);
        $build = function (array $changed, array $candidates = []) use ($builder, $git, $head, $index, $history, $limit, $rules): ?array {
            $retrievalStarted = hrtime(true);
            try {
                return $builder->build($git, $head, $index, $changed, $history, $limit, $rules, $candidates);
            } catch (RuntimeException $failure) {
                $this->error ??= ReviewText::clean($failure->getMessage(), 300);

                return null;
            } finally {
                $this->retrievalMs += self::elapsed($retrievalStarted);
            }
        };

        $discovery = $previous['discovery'] ?? [];
        $verification = $previous['verification'] ?? [];
        $discoveryContext = $full ? ($previous['discoveryContext'] ?? []) : null;
        $verificationContext = $full ? ($previous['verificationContext'] ?? []) : null;
        $readBatches = $previous['readBatches'] ?? [];
        $concluded = $previous['concluded'] ?? [];
        $summary = $previous['summary'] ?? '';
        $reported = $previous['reported'] ?? false;
        $candidates = $previous['candidates'] ?? [];
        $evidence = $previous['evidence'] ?? [];
        foreach ($this->waves(self::unfinished($batches, $discovery), false, $full) as [$wave, $remaining]) {
            // Leave time for evidence checking once there are candidates to verify.
            $discoveryDeadline = $this->deadline - ($full || $candidates === [] ? 0 : 40_000_000_000);
            if (hrtime(true) >= $discoveryDeadline) {
                break;
            }
            $contexts = [];
            foreach ($wave as $id => $changed) {
                if (($context = $discoveryContext[$id]['context'] ?? $build($changed)) !== null) {
                    $contexts[$id] = $context;
                }
            }
            [$read, $reviews, $gaps, $failed] = $this->investigate($contexts, $discoveryDeadline, $lookup, $remaining, $discoveryContext);
            $this->rememberWave($discovery, $failed, $reviews, $gaps, array_diff_key($wave, $contexts), $discoveryContext);
            if ($read === [] && $readBatches === [] && ! $full) {
                break;
            }
            $readBatches += array_fill_keys($read, true);
            $concluded += array_fill_keys(array_keys($reviews), true);
            foreach ($reviews as $id => $review) {
                $summary = $review['summary'];
                $reported = $reported || $review['findings'] !== [];
                foreach ($this->findings($contexts[$id], $review['findings']) as $finding) {
                    $candidates[Evidence::fingerprint($finding)] ??= [$id, $finding];
                    if (isset($contexts[$id]['evidence_notes'])) {
                        $evidence[$id] = array_intersect_key($contexts[$id], ['references' => true, 'evidence_notes' => true]);
                    }
                }
            }
        }

        $findings = $previous['findings'] ?? [];
        $checked = $previous['checked'] ?? 0;
        $more = $full && self::unfinished($batches, $discovery) !== [];
        if (! $more) {
            [$confirmed, $processed, $more] = $this->verify($batches, $candidates, $limit, $build, $lookup, $evidence, $verification, $verificationContext);
            $findings += $confirmed;
            $checked += $processed;
        }
        $reviewed = [];
        foreach (array_intersect_key($batches, $readBatches) as $batch) {
            foreach ($batch as $entry) {
                $path = $entry['path'];
                $reviewed[$path] = ($reviewed[$path] ?? 0) + 1;
            }
        }
        $reviewedBatches = count($readBatches);
        $concludedBatches = count($concluded);
        $total = $result['context']['changed'];
        $fullyReviewed = count(array_intersect_assoc($reviewed, $totals));
        $pending = count($candidates) - $checked;
        $published = $findings;
        $confirmedCount = count($findings);
        $combined = [...array_values($published), ...$result['findings']];
        $limited = count($combined) > self::MAX_RESULT_FINDINGS;
        $partial = $limited || $fullyReviewed < $total || $concludedBatches < count($batches) || $pending > 0 || $this->contextPending > 0;
        $result['stages']['ai'] = $reviewedBatches === 0 ? 'failed' : ($partial ? 'partial' : 'completed');
        $error = $this->error ?? $previous['error'] ?? null;
        $details = $error;
        if ($limited) {
            $confirmedTotal = count($combined);
            uasort($combined, fn ($a, $b) => self::SEVERITY_ORDER[$a['severity']] <=> self::SEVERITY_ORDER[$b['severity']]);
            $combined = array_slice($combined, 0, self::MAX_RESULT_FINDINGS, true);
            $details = trim(sprintf('The review confirmed %d findings and included the %d highest-severity findings in the result.',
                $confirmedTotal, count($combined)).' '.$details);
        }
        if ($this->contextPending > 0) {
            $result['errors']['ai'] = ReviewText::clean('Context incomplete: '.implode(' ', array_keys($this->contextGaps))
                .($details ? ' '.$details : ''), ReviewEngine::MAX_AI_ERROR_BYTES);
        } elseif ($partial) {
            $result['errors']['ai'] = $details ?? 'The AI review reached a time, request, or evidence limit before it finished.';
        }
        if ($reviewedBatches > 0) {
            $result['summary'] = count($batches) === 1 && ! $reported && ! $partial
                ? ReviewText::clean($summary, 1800)
                : sprintf('AI read the full diff for %d of %d changed files. %d of %d batches returned a final review. Confirmed findings: %d.',
                    $fullyReviewed, $total, $concludedBatches, count($batches), $confirmedCount);
        }
        $result['findings'] = array_values($combined);
        $model = $result['model'] = $this->model;
        $usage = $this->usage;
        $latency = ($previous['latency'] ?? 0) + max(0, self::elapsed($started) - $this->retrievalMs);
        $result['usage'] = $usage + ['latency_ms' => $latency];
        $result['context']['references'] = array_slice(array_map(strval(...), array_keys($this->references)), 0, 100);
        $priorStats = $previous['stats'] ?? [];
        $stats = [
            'retrieval_ms' => ($priorStats['retrieval_ms'] ?? 0) + $this->retrievalMs,
            'ai_requests' => ($priorStats['ai_requests'] ?? 0) + $this->requests,
            'verification_requests' => ($priorStats['verification_requests'] ?? 0) + $this->verificationRequests,
            'context_followups' => ($priorStats['context_followups'] ?? 0) + $this->followups,
            'input_bytes' => max($priorStats['input_bytes'] ?? 0, $this->inputBytes),
        ];
        $result['context'] += $index->stats() + [
            'budget' => $budget,
            'tokens_upper_bound' => $stats['ai_requests'] ? $stats['input_bytes'] + ReviewEngine::PROMPT_OVERHEAD : 0,
            'history_count' => count($this->historyUsed),
            'changed_sent' => count($reviewed), 'changed_reviewed' => $fullyReviewed, 'truncated' => count($reviewed) - $fullyReviewed,
            'change_batches' => count($batches), 'reviewed_batches' => $reviewedBatches, 'concluded_batches' => $concludedBatches,
            'verification_pending' => $pending, 'context_pending' => $this->contextPending,
        ] + $stats;

        if ($full) {
            $advanced = $discovery !== ($previous['discovery'] ?? []) || $verification !== ($previous['verification'] ?? [])
                || $discoveryContext !== ($previous['discoveryContext'] ?? []) || $verificationContext !== ($previous['verificationContext'] ?? []);
            $progress['pending'] = $more && $advanced && ! $this->stopped;
            $progress['ai'] = compact('discovery', 'verification', 'discoveryContext', 'verificationContext', 'readBatches', 'concluded', 'summary', 'reported',
                'candidates', 'evidence', 'findings', 'checked', 'model', 'usage', 'latency', 'error', 'stats') + [
                'references' => $this->references, 'historyUsed' => $this->historyUsed,
                'contextPending' => $this->contextPending, 'contextGaps' => $this->contextGaps,
            ];
        }

        return $result;
    }

    private function verify(array $batches, array $candidates, int $limit, Closure $build, ContextLookup $lookup, array $evidence, array &$attempts, ?array &$continuations): array
    {
        $full = $continuations !== null;
        uasort($candidates, fn ($a, $b) => self::SEVERITY_ORDER[$a[1]['severity']] <=> self::SEVERITY_ORDER[$b[1]['severity']]);
        $byBatch = [];
        foreach ($full ? $candidates : array_slice($candidates, 0, self::QUICK_VERIFICATIONS) as [$id, $finding]) {
            $candidate = array_diff_key($finding, ['source' => true, 'rule' => true]);
            $byBatch[$id][] = $candidate;
        }
        $plans = [];
        $candidateLimit = (int) ($limit * .22);
        foreach ($byBatch as $id => $rows) {
            $group = [];
            foreach ($rows as $row) {
                if (ContextBuilder::bytes([$row]) > $candidateLimit) {
                    $row['description'] = ReviewText::clean($row['description'], min(420, (int) ($limit * .076)));
                    if (ContextBuilder::bytes([$row]) > $candidateLimit) {
                        continue;
                    }
                }
                if (ContextBuilder::bytes([...$group, $row]) > $candidateLimit) {
                    $plans[] = [$id, $group];
                    $group = [];
                }
                $group[] = $row;
            }
            if ($group !== []) {
                $plans[] = [$id, $group];
            }
        }

        $confirmed = [];
        $checked = 0;
        foreach ($this->waves(self::unfinished($plans, $attempts), true, $full) as [$wave, $remaining]) {
            if (hrtime(true) >= $this->deadline) {
                break;
            }
            $contexts = [];
            foreach ($wave as $key => [$id, $rows]) {
                if (isset($continuations[$key])) {
                    $contexts[$key] = $continuations[$key]['context'];
                    continue;
                }
                $context = $build($batches[$id], $rows);
                if ($context === null) {
                    continue;
                }
                if (isset($evidence[$id])) {
                    $context = $lookup->forVerification($context, $evidence[$id]);
                }
                $context['candidates'] = array_map(
                    fn ($finding) => array_diff_key($finding, ['source' => true, 'rule' => true]),
                    $this->findings($context, $rows),
                );
                if ($context['candidates'] !== []) {
                    $contexts[$key] = $context;
                }
            }
            [, $reviews, $gaps, $failed] = $this->investigate($contexts, $this->deadline, $lookup, $remaining, $continuations);
            $this->rememberWave($attempts, $failed, $reviews, $gaps, array_diff_key($wave, $contexts), $continuations);
            foreach ($reviews as $key => $review) {
                $context = $contexts[$key];
                if (isset($review['confirmed_candidates'])) {
                    $accepted = array_map(fn (int $number) => $context['candidates'][$number - 1] + ['source' => 'ai', 'rule' => 'ai-review'],
                        $review['confirmed_candidates']);
                } else {
                    // Older clients and providers echo the candidates instead of returning their numbers.
                    $accepted = array_filter($this->findings($context, $review['findings']), fn (array $finding) =>
                        in_array(array_diff_key($finding, ['source' => true, 'rule' => true]), $context['candidates'], true));
                }
                $matches = [];
                foreach ($accepted as $finding) {
                    $fingerprint = Evidence::fingerprint($finding);
                    $matches[$fingerprint] = $candidates[$fingerprint][1];
                }
                $confirmed += $matches;
                $checked += isset($gaps[$key]) ? count($matches) : count($context['candidates']);
            }
        }

        return [$confirmed, $checked, $full && self::unfinished($plans, $attempts) !== []];
    }

    private static function unfinished(array $plans, array $attempts): array
    {
        return array_diff_key($plans, array_filter($attempts, fn (int $count) => $count === self::MAX_BATCH_ATTEMPTS));
    }

    private function waves(array $plans, bool $verify, bool $full): iterable
    {
        if (! $full) {
            $plans = array_slice($plans, 0, $this->callsLeft($verify), true);
        }
        $offset = 0;
        while ($offset < count($plans) && ! $this->stopped) {
            $size = min(self::CONCURRENCY, $this->callsLeft($verify));
            if ($size === 0) {
                break;
            }
            $wave = array_slice($plans, $offset, $size, true);
            $offset += count($wave);
            yield [$wave, $full ? 0 : count($plans) - $offset];
        }
    }

    private function rememberWave(array &$attempts, array $failed, array $reviews, array $gaps, array $unbuildable, ?array &$continuations): void
    {
        if ($continuations !== null) {
            foreach ($unbuildable + $reviews as $key => $_) {
                $attempts[$key] = self::MAX_BATCH_ATTEMPTS;
            }
            foreach ($failed as $key => $_) {
                $attempts[$key] = ($attempts[$key] ?? 0) + 1;
            }
            $done = array_filter($attempts, fn (int $count) => $count === self::MAX_BATCH_ATTEMPTS);
            $continuations = array_diff_key($continuations, $done);
            $gaps = array_intersect_key($gaps, $done);
        }
        $this->contextPending += count($gaps);
        $this->contextGaps = array_slice($this->contextGaps + array_fill_keys($gaps, true), 0, 50, true);
    }

    /** Count a diff as read once. Only a final answer can propose or confirm findings. */
    private function investigate(array &$contexts, int $deadline, ContextLookup $lookup, int $reservedCalls, ?array &$continuations): array
    {
        $full = $continuations !== null;
        $next = $contexts;
        $state = array_intersect_key($continuations ?? [], $contexts);
        $read = $finished = $gaps = $failed = $retry = [];
        for ($round = 0; $next !== [] && hrtime(true) < $deadline; $round++) {
            $verify = reset($next)['review_pass'] === 'verify';
            $calls = $this->callsLeft($verify);
            if ($calls === 0) {
                break;
            }
            $atFollowUpLimit = $round >= self::QUICK_FOLLOWUPS;
            $limitReason = $atFollowUpLimit ? 'The batch follow-up limit was reached' : 'The pass request budget ran out of room for another lookup';
            // Give every scheduled batch an initial call before spending its slot on a lookup.
            $spare = max(0, $calls - count($next) - $reservedCalls);
            $sending = [];
            foreach (array_slice($next, 0, $calls, true) as $key => $context) {
                if (hrtime(true) >= $deadline) {
                    break;
                }
                if (isset($state[$key]['notes'])) {
                    $next[$key] = $context = $this->readRequestedContext($context, $state[$key], $lookup, $full);
                }
                if (! $full && $context['can_request_context']) {
                    $context['can_request_context'] = ! $atFollowUpLimit && $spare-- > 0;
                }
                $sending[$key] = $context;
            }
            $contexts = array_replace($contexts, $sending);
            $called = [];
            $responses = $this->request($sending, $deadline, $called, $state);
            if ($called === []) {
                break;
            }
            $next = array_diff_key($next, $called);
            foreach (array_diff_key($called, $responses) as $key => $_) {
                $failed[$key] = true;
                if (isset($state[$key])) {
                    $retry[$key] = $sending[$key];
                    $gaps[$key] = $state[$key]['gap'] ?? 'A follow-up call did not finish.';
                }
            }
            foreach ($responses as $key => $response) {
                $read[$key] = true;
                $context = $sending[$key];
                $asked = isset($response['context_request']) && $response['context_request'] !== [];
                if ($asked) {
                    $state[$key]['queue'][] = $response['context_request'];
                }
                $queued = ! empty($state[$key]['queue']);
                $gap = $state[$key]['gap'] ?? null;
                if (! $context['can_request_context'] && $queued) {
                    $gap ??= $limitReason.' before reading '.self::lookupLabel($state[$key]['queue'][0]).'.';
                }
                if (! $asked && (! $queued || ! $context['can_request_context'])) {
                    if (($response['context_incomplete'] ?? false) === true) {
                        if (! $context['can_request_context']) {
                            $gap ??= $limitReason.'.';
                        }
                        $reason = str_replace(["\n", "\t"], ' ', ReviewText::clean($response['missing_evidence'] ?? null, 160));
                        $detail = $reason === '' ? 'The model did not specify what evidence it needed.' : 'Missing evidence (model): '.$reason;
                        $gap = trim(($gap ?? '').' '.$detail);
                    }
                    if ($gap !== null) {
                        $gaps[$key] = $gap;
                    }
                    if (! empty($response['notes'])) {
                        $contexts[$key]['evidence_notes'] = ContextLookup::notes($context, $response['notes']);
                    }
                    $finished[$key] = $response;
                    continue;
                }
                if (! $context['can_request_context']) {
                    $failed[$key] = true;
                    $gaps[$key] = $gap;
                    if ($full) {
                        $retry[$key] = $context;
                        $state[$key]['queue'] = [];
                    }
                    continue;
                }
                $state[$key]['notes'] = ContextLookup::notes($context, $response['notes'] ?? []);
                $next[$key] = $context;
            }
        }

        if ($full) {
            $continuations = array_diff_key($continuations, $contexts);
            foreach (array_intersect_key($next + $retry, $state) as $key => $context) {
                $continuations[$key] = ['context' => $context] + $state[$key];
            }
        } else {
            foreach (array_intersect_key($next, $state) as $key => $_) {
                $gaps[$key] ??= $state[$key]['gap'] ?? 'The review deadline expired before a requested follow-up.';
            }
        }

        return [array_keys($read), $finished, $gaps, $failed];
    }

    private function readRequestedContext(array $context, array &$state, ContextLookup $lookup, bool $full): array
    {
        $request = array_shift($state['queue']);
        $notes = $state['notes'];
        unset($state['notes']);
        $reason = 'The lookup request was invalid.';
        $repeated = false;
        if (is_array($request)) {
            $request = array_intersect_key($request, array_fill_keys(['path', 'symbol', 'start_line', 'end_line', 'snapshot', 'from_path'], true));
            ksort($request);
            $id = hash('sha256', ReviewPrompt::encode($request));
            $label = self::lookupLabel($request);
            $reason = 'Repeated lookup: '.$label.'.';
            $repeated = isset($state['seen'][$id]);
            if (! $repeated) {
                $state['seen'][$id] = true;
                $reason = 'Could not supply '.$label.' from the pinned source.';
                $started = hrtime(true);
                try {
                    $followUp = $lookup->followUp($context, $request, $notes, $remaining, $failureReason);
                    if ($followUp === null) {
                        $reason = 'Requested source '.$label.' '.$failureReason.'.';
                    } else {
                        $excerpt = hash('sha256', ReviewPrompt::encode($followUp['references'][0]));
                        if (! isset($state['supplied'][$excerpt])) {
                            $state['supplied'][$excerpt] = true;
                            unset($state['gap']);
                            if ($remaining !== null) {
                                array_unshift($state['queue'], $remaining);
                            }

                            return $followUp;
                        }
                        $repeated = true;
                        $reason = 'Repeated lookup: '.$label.'.';
                    }
                } catch (RuntimeException $failure) {
                    $this->error ??= ReviewText::clean($failure->getMessage(), 300);
                } finally {
                    $this->retrievalMs += self::elapsed($started);
                }
            }
        }
        // A full review can correct a failed request, but should not loop on a repeated read.
        $canCorrect = $full && ! $repeated && $state['queue'] === [] && ! isset($state['gap']);
        $state['gap'] = $reason;

        return $lookup->withUnavailableContext($context, $notes, $reason, $canCorrect);
    }

    private static function lookupLabel(mixed $request): string
    {
        $target = $request['path'] ?? $request['symbol'] ?? null;
        if (! is_array($request) || ! is_string($target) || ! ContextBuilder::usablePath($target)) {
            return 'the requested excerpt';
        }
        $label = ReviewText::clean($target, 120);
        if (is_int($start = $request['start_line'] ?? null) && $start > 0) {
            $label .= ':'.$start;
            if (is_int($end = $request['end_line'] ?? null) && $end > $start) {
                $label .= '–'.$end;
            }
        }

        return ($request['snapshot'] ?? null) === 'base' ? $label.' (base)' : $label;
    }

    private function callsLeft(bool $verify): int
    {
        return $verify ? self::MAX_VERIFICATION_REQUESTS - $this->verificationRequests
            : self::MAX_DISCOVERY_REQUESTS - ($this->requests - $this->verificationRequests);
    }

    private function request(array $contexts, int $deadline, array &$attempted, array $investigations): array
    {
        if ($contexts === [] || hrtime(true) >= $deadline) {
            return [];
        }
        if ($this->mayReview !== null && ! ($this->mayReview)()) {
            $this->error = 'Repository access or the AI settings changed during the review.';
            $this->stopped = true;

            return [];
        }

        $pending = [];
        foreach ($contexts as $key => $context) {
            $remaining = ($deadline - hrtime(true)) / 1e9;
            $verify = $context['review_pass'] === 'verify';
            if ($remaining <= 0 || $this->callsLeft($verify) === 0) {
                break;
            }
            $attempted[$key] = true;
            $bytes = ContextBuilder::bytes($context);
            if ($bytes > $this->inputLimit) {
                $this->error ??= 'The required review evidence exceeds the per-request input budget.';
                continue;
            }
            $this->requests++;
            $this->verificationRequests += (int) $verify;
            $this->followups += (int) isset($investigations[$key]);
            $this->inputBytes = max($this->inputBytes, $bytes);
            try {
                $pending[$key] = $this->reviewer instanceof ConcurrentAiReviewer
                    ? $this->reviewer->reviewAsync($context, $remaining)
                    : Create::promiseFor($this->reviewer->review($context));
            } catch (RuntimeException $failure) {
                $pending[$key] = Create::rejectionFor($failure);
            }
        }

        $reviews = [];
        foreach (Utils::settle($pending)->wait() as $key => $outcome) {
            $review = $outcome['value'] ?? [];
            if (! is_string($review['summary'] ?? null) || ! is_array($review['findings'] ?? null)) {
                $reason = $outcome['reason'] ?? null;
                $this->error ??= $reason instanceof RuntimeException
                    ? ReviewText::clean($reason->getMessage(), 300) : 'The AI provider did not complete a review request.';
                continue;
            }
            if ($contexts[$key]['review_pass'] === 'verify' && array_key_exists('confirmed_candidates', $review)) {
                $numbers = $review['confirmed_candidates'];
                $count = count($contexts[$key]['candidates']);
                if ($review['findings'] !== [] || ! is_array($numbers) || ! array_is_list($numbers)
                    || array_filter($numbers, fn ($number) => ! is_int($number) || $number < 1 || $number > $count)) {
                    $this->error ??= 'The verifier did not return valid candidate numbers.';
                    continue;
                }
            }
            $reviews[$key] = $review;
            $this->model ??= isset($review['model']) ? ReviewText::clean($review['model'], 150) : null;
            foreach (['input_tokens', 'output_tokens', 'cost_usd'] as $metric) {
                $amount = $review['usage'][$metric] ?? null;
                if (is_numeric($amount) && is_finite((float) $amount) && $amount >= 0) {
                    $this->usage[$metric] = ($this->usage[$metric] ?? 0) + $amount;
                }
            }
            foreach ($contexts[$key]['references'] as $reference) {
                $this->references[$reference['path']] = true;
            }
            foreach ($contexts[$key]['history'] as $entry) {
                $this->historyUsed[hash('sha256', ReviewPrompt::encode($entry))] = true;
            }
        }

        return $reviews;
    }

    private function findings(array $context, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $source = ContextBuilder::sourceLines($context);
        $findings = [];
        foreach (array_slice($rows, 0, self::MAX_BATCH_FINDINGS) as $row) {
            if (! is_array($row) || ! is_string($path = $row['path'] ?? null) || ! is_int($line = $row['line'] ?? null)
                || ! isset($source[$path][$line]) || ! in_array($severity = $row['severity'] ?? null, ['low', 'medium', 'high', 'critical'], true)) {
                continue;
            }
            $evidence = ReviewText::clean($row['evidence'] ?? null, 200);
            $title = ReviewText::clean($row['title'] ?? null, 160);
            $description = ReviewText::clean($row['description'] ?? null, 1400);
            if ($evidence !== '' && $title !== '' && $description !== '' && str_contains($source[$path][$line], $evidence)) {
                $findings[] = compact('title', 'description', 'severity', 'path', 'line', 'evidence') + ['source' => 'ai', 'rule' => 'ai-review'];
            }
        }

        return $findings;
    }

    private static function elapsed(int $since): int
    {
        return (int) ((hrtime(true) - $since) / 1e6);
    }
}
