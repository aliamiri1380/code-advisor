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
    private const MAX_FOLLOWUPS_PER_PASS = 2;
    private const MAX_FINDINGS = 40;
    // Leave room for the security scanners within the shared managed sync result limit.
    private const MAX_RESULT_FINDINGS = 50;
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
        $lookup = new ContextLookup($git, $head, $index->head['files'], $limit);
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
                if (($context = $build($changed)) !== null) {
                    $contexts[$id] = $context;
                }
            }
            [$read, $reviews, $gaps, $attempted] = $this->investigate($contexts, $discoveryDeadline, $lookup, $remaining);
            $this->rememberWave($discovery, $attempted, $reviews, $gaps, array_diff_key($wave, $contexts), $full);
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
            [$confirmed, $processed, $more] = $this->verify($batches, $candidates, $limit, $build, $lookup, $evidence, $verification, $full);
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
        $limited = $confirmedCount > self::MAX_RESULT_FINDINGS;
        $partial = $limited || $fullyReviewed < $total || $concludedBatches < count($batches) || $pending > 0 || $this->contextPending > 0;
        $result['stages']['ai'] = $reviewedBatches === 0 ? 'failed' : ($partial ? 'partial' : 'completed');
        $error = $this->error ?? $previous['error'] ?? null;
        $details = $error;
        if ($limited) {
            uasort($published, fn ($a, $b) => self::SEVERITY_ORDER[$a['severity']] <=> self::SEVERITY_ORDER[$b['severity']]);
            $published = array_slice($published, 0, self::MAX_RESULT_FINDINGS);
            $details = trim(sprintf('The AI review confirmed %d findings and included the %d highest-severity findings in the result.',
                $confirmedCount, count($published)).' '.$details);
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
        $result['findings'] = [...array_values($published), ...$result['findings']];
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
            $advanced = $discovery !== ($previous['discovery'] ?? []) || $verification !== ($previous['verification'] ?? []);
            $progress['pending'] = $more && $advanced && ! $this->stopped;
            $progress['ai'] = compact('discovery', 'verification', 'readBatches', 'concluded', 'summary', 'reported',
                'candidates', 'evidence', 'findings', 'checked', 'model', 'usage', 'latency', 'error', 'stats') + [
                'references' => $this->references, 'historyUsed' => $this->historyUsed,
                'contextPending' => $this->contextPending, 'contextGaps' => $this->contextGaps,
            ];
        }

        return $result;
    }

    private function verify(array $batches, array $candidates, int $limit, Closure $build, ContextLookup $lookup, array $evidence, array &$attempts, bool $full): array
    {
        uasort($candidates, fn ($a, $b) => self::SEVERITY_ORDER[$a[1]['severity']] <=> self::SEVERITY_ORDER[$b[1]['severity']]);
        $byBatch = [];
        foreach ($full ? $candidates : array_slice($candidates, 0, self::MAX_FINDINGS) as [$id, $finding]) {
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
            [, $reviews, $gaps, $attempted] = $this->investigate($contexts, $this->deadline, $lookup, $remaining);
            $this->rememberWave($attempts, $attempted, $reviews, $gaps, array_diff_key($wave, $contexts), $full);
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
            $calls = $this->callsLeft($verify);
            // Full reviews reserve room for each batch's follow-ups, moving later batches to another slice if needed.
            $size = min(self::CONCURRENCY, $full ? intdiv($calls, 1 + self::MAX_FOLLOWUPS_PER_PASS) : $calls);
            if ($size === 0) {
                break;
            }
            $wave = array_slice($plans, $offset, $size, true);
            $offset += count($wave);
            yield [$wave, $full ? 0 : count($plans) - $offset];
        }
    }

    private function rememberWave(array &$attempts, array $called, array $reviews, array $gaps, array $unbuildable, bool $full): void
    {
        if ($full) {
            foreach ($unbuildable as $key => $_) {
                $attempts[$key] = self::MAX_BATCH_ATTEMPTS;
            }
            foreach ($called as $key => $_) {
                $attempts[$key] = isset($reviews[$key]) ? self::MAX_BATCH_ATTEMPTS : ($attempts[$key] ?? 0) + 1;
            }
            $gaps = array_intersect_key($gaps, array_filter($attempts, fn (int $count) => $count === self::MAX_BATCH_ATTEMPTS));
        }
        $this->contextPending += count($gaps);
        $this->contextGaps = array_slice($this->contextGaps + array_fill_keys($gaps, true), 0, 50, true);
    }

    /** Count a diff as read once. Only a final answer can propose or confirm findings. */
    private function investigate(array &$contexts, int $deadline, ContextLookup $lookup, int $reservedCalls): array
    {
        $next = $contexts;
        $read = $finished = $seen = $queued = $gaps = $attempted = [];
        for ($round = 0; $next !== []; $round++) {
            $verify = reset($next)['review_pass'] === 'verify';
            $atFollowUpLimit = $round >= self::MAX_FOLLOWUPS_PER_PASS;
            $limitReason = $atFollowUpLimit ? 'The batch follow-up limit was reached' : 'The pass request budget ran out of room for another lookup';
            // Give every scheduled batch an initial call before spending its slot on a lookup.
            $spare = max(0, $this->callsLeft($verify) - count($next) - $reservedCalls);
            foreach ($next as $key => $context) {
                if ($context['can_request_context']) {
                    $next[$key]['can_request_context'] = ! $atFollowUpLimit && $spare-- > 0;
                }
            }
            $contexts = array_replace($contexts, $next);
            $responses = $this->request($next, $deadline, $attempted, followUp: $round > 0);
            if ($round === 0) {
                $read = array_keys($responses);
            } else {
                foreach (array_keys(array_diff_key($next, $responses)) as $key) {
                    $gaps[$key] ??= 'A follow-up call did not finish.';
                }
            }
            $next = [];
            foreach ($responses as $key => $response) {
                $context = $contexts[$key];
                $asked = isset($response['context_request']) && $response['context_request'] !== [];
                if ($asked) {
                    $queued[$key][] = $response['context_request'];
                }
                if (! $context['can_request_context'] && ! empty($queued[$key])) {
                    $gaps[$key] ??= $limitReason.' before reading '.self::lookupLabel($queued[$key][0]).'.';
                }
                if (! $asked && (empty($queued[$key]) || ! $context['can_request_context'])) {
                    if (($response['context_incomplete'] ?? false) === true) {
                        if (! $context['can_request_context']) {
                            $gaps[$key] ??= $limitReason.'.';
                        }
                        $reason = str_replace(["\n", "\t"], ' ', ReviewText::clean($response['missing_evidence'] ?? null, 160));
                        $detail = $reason === '' ? 'The model did not specify what evidence it needed.' : 'Missing evidence (model): '.$reason;
                        $gaps[$key] = trim(($gaps[$key] ?? '').' '.$detail);
                    }
                    if (! empty($response['notes'])) {
                        $contexts[$key]['evidence_notes'] = ContextLookup::notes($context, $response['notes']);
                    }
                    $finished[$key] = $response;
                    continue;
                }
                if (! $context['can_request_context']) {
                    continue;
                }
                if (hrtime(true) >= $deadline) {
                    $gaps[$key] ??= 'The review deadline expired before a requested read.';
                    continue;
                }
                $request = array_shift($queued[$key]);
                $notes = $response['notes'] ?? [];
                $reason = 'The lookup request was invalid.';
                if (is_array($request)) {
                    ksort($request);
                    $id = ReviewPrompt::encode($request);
                    $label = self::lookupLabel($request);
                    $reason = 'Repeated lookup: '.$label.'.';
                    if (! isset($seen[$key][$id])) {
                        $seen[$key][$id] = true;
                        $reason = 'Could not supply '.$label.' from the pinned source.';
                        $started = hrtime(true);
                        try {
                            $remaining = null;
                            $failureReason = null;
                            $followUp = $lookup->followUp($context, $request, $notes, $remaining, $failureReason);
                            if ($followUp !== null) {
                                if ($remaining !== null) {
                                    array_unshift($queued[$key], $remaining);
                                }
                                $next[$key] = $followUp;
                                continue;
                            }
                            $reason = 'Requested source '.$label.' '.$failureReason.'.';
                        } catch (RuntimeException $failure) {
                            $this->error ??= ReviewText::clean($failure->getMessage(), 300);
                        } finally {
                            $this->retrievalMs += self::elapsed($started);
                        }
                    }
                }
                $gaps[$key] = $reason;
                $next[$key] = $lookup->finishWithAvailable($context, $notes, $reason);
            }
        }
        return [$read, $finished, $gaps, $attempted];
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

        return $label;
    }

    private function callsLeft(bool $verify): int
    {
        return $verify ? self::MAX_VERIFICATION_REQUESTS - $this->verificationRequests
            : self::MAX_DISCOVERY_REQUESTS - ($this->requests - $this->verificationRequests);
    }

    private function request(array $contexts, int $deadline, array &$attempted, bool $followUp = false): array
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
            $this->followups += (int) $followUp;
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
        foreach (array_slice($rows, 0, self::MAX_FINDINGS) as $row) {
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
