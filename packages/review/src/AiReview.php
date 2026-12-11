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
    ): array {
        $started = hrtime(true);
        $this->inputLimit = $budget - ReviewEngine::PROMPT_OVERHEAD;
        $limit = $this->inputLimit - 1; // The final turn's JSON false takes one more byte than true.
        $builder = new ContextBuilder();
        [$batches, $totals] = $builder->batches($patches, $limit);
        if ($batches === []) {
            $result['stages']['ai'] = 'unavailable';
            $result['errors']['ai'] = 'No eligible text diff fit into the AI review input.';

            return $result;
        }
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

        $reviewed = [];
        $reviewedBatches = 0;
        $concludedBatches = 0;
        $summary = '';
        $reported = false;
        $candidates = [];
        $evidence = [];
        $plannedBatches = array_slice($batches, 0, self::MAX_DISCOVERY_REQUESTS);
        $remainingBatches = count($plannedBatches);
        foreach (array_chunk($plannedBatches, self::CONCURRENCY, true) as $wave) {
            // Leave time for evidence checking once there are candidates to verify.
            $discoveryDeadline = $this->deadline - ($candidates === [] ? 0 : 40_000_000_000);
            if ($this->stopped || $this->callsLeft(false) === 0 || hrtime(true) >= $discoveryDeadline) {
                break;
            }
            $contexts = [];
            foreach ($wave as $id => $changed) {
                if (($context = $build($changed)) !== null) {
                    $contexts[$id] = $context;
                }
            }
            $remainingBatches -= count($wave);
            [$read, $reviews] = $this->investigate($contexts, $discoveryDeadline, $lookup, $remainingBatches);
            $concludedBatches += count($reviews);
            if ($read === [] && $reviewedBatches === 0) {
                break;
            }
            foreach ($read as $id) {
                $reviewedBatches++;
                foreach ($batches[$id] as $entry) {
                    $path = $entry['path'];
                    $reviewed[$path] = ($reviewed[$path] ?? 0) + 1;
                }
            }
            foreach ($reviews as $id => $review) {
                $summary = $review['summary'];
                $reported = $reported || $review['findings'] !== [];
                foreach ($this->findings($contexts[$id], $review['findings']) as $finding) {
                    $candidates[Evidence::fingerprint($finding)] ??= [$id, $finding];
                    if (isset($contexts[$id]['evidence_notes'])) {
                        $evidence[$id] = $contexts[$id];
                    }
                }
            }
        }

        [$findings, $checked] = $this->verify($batches, $candidates, $limit, $build, $lookup, $evidence);
        $total = $result['context']['changed'];
        $fullyReviewed = count(array_intersect_assoc($reviewed, $totals));
        $pending = count($candidates) - $checked;
        $partial = $fullyReviewed < $total || $pending > 0 || $this->contextPending > 0;
        $result['stages']['ai'] = $reviewedBatches === 0 ? 'failed' : ($partial ? 'partial' : 'completed');
        if ($this->contextPending > 0) {
            $result['errors']['ai'] = ReviewText::clean('Context incomplete: '.implode(' ', array_keys($this->contextGaps))
                .($this->error ? ' '.$this->error : ''), ReviewEngine::MAX_AI_ERROR_BYTES);
        } elseif ($this->error !== null) {
            $result['errors']['ai'] = $this->error;
        } elseif ($reviewedBatches < count($batches) || $pending > 0) {
            $result['errors']['ai'] = 'The AI review reached a time, request, or evidence limit before it finished.';
        }
        if ($reviewedBatches > 0) {
            $result['summary'] = count($batches) === 1 && ! $reported && ! $partial
                ? ReviewText::clean($summary, 1800)
                : sprintf('AI read the full diff for %d of %d changed files. %d of %d batches returned a final review. Confirmed findings: %d.',
                    $fullyReviewed, $total, $concludedBatches, count($batches), count($findings));
        }
        $result['findings'] = [...$findings, ...$result['findings']];
        $result['model'] = $this->model;
        $result['usage'] = $this->usage + ['latency_ms' => max(0, self::elapsed($started) - $this->retrievalMs)];
        $result['context']['references'] = array_slice(array_map(strval(...), array_keys($this->references)), 0, 100);
        $result['context'] += $index->stats() + [
            'budget' => $budget, 'input_bytes' => $this->inputBytes,
            'tokens_upper_bound' => $this->requests ? $this->inputBytes + ReviewEngine::PROMPT_OVERHEAD : 0,
            'history_count' => count($this->historyUsed), 'retrieval_ms' => $this->retrievalMs,
            'changed_sent' => count($reviewed), 'changed_reviewed' => $fullyReviewed, 'truncated' => count($reviewed) - $fullyReviewed,
            'change_batches' => count($batches), 'reviewed_batches' => $reviewedBatches, 'concluded_batches' => $concludedBatches,
            'ai_requests' => $this->requests, 'verification_requests' => $this->verificationRequests, 'verification_pending' => $pending,
            'context_followups' => $this->followups, 'context_pending' => $this->contextPending,
        ];

        return $result;
    }

    private function verify(array $batches, array $candidates, int $limit, Closure $build, ContextLookup $lookup, array $evidence): array
    {
        $severity = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
        uasort($candidates, fn ($a, $b) => $severity[$a[1]['severity']] <=> $severity[$b[1]['severity']]);
        $byBatch = [];
        foreach (array_slice($candidates, 0, self::MAX_FINDINGS) as [$id, $finding]) {
            $candidate = array_diff_key($finding, ['source' => true, 'rule' => true]);
            $candidate['description'] = ReviewText::clean($candidate['description'], min(420, (int) ($limit * .076)));
            $byBatch[$id][] = $candidate;
        }
        $plans = [];
        $candidateLimit = (int) ($limit * .22);
        foreach ($byBatch as $id => $rows) {
            $group = [];
            foreach ($rows as $row) {
                if (ContextBuilder::bytes([$row]) > $candidateLimit) {
                    continue;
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
        $plans = array_slice($plans, 0, self::MAX_VERIFICATION_REQUESTS);
        $remainingPlans = count($plans);
        foreach (array_chunk($plans, self::CONCURRENCY, true) as $wave) {
            if ($this->stopped || $this->callsLeft(true) === 0 || hrtime(true) >= $this->deadline) {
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
            $remainingPlans -= count($wave);
            [, $reviews, $gaps] = $this->investigate($contexts, $this->deadline, $lookup, $remainingPlans);
            foreach ($reviews as $key => $review) {
                $context = $contexts[$key];
                $matches = [];
                foreach ($this->findings($context, $review['findings']) as $finding) {
                    $candidate = array_diff_key($finding, ['source' => true, 'rule' => true]);
                    if (in_array($candidate, $context['candidates'], true)) {
                        $matches[Evidence::fingerprint($finding)] = $finding;
                    }
                }
                $confirmed += $matches;
                $checked += isset($gaps[$key]) ? count($matches) : count($context['candidates']);
            }
        }

        return [array_values($confirmed), $checked];
    }

    /** Count a diff as read once. Only a final answer can propose or confirm findings. */
    private function investigate(array &$contexts, int $deadline, ContextLookup $lookup, int $reservedCalls): array
    {
        $next = $contexts;
        $read = $finished = $seen = $queued = $gaps = [];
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
            $responses = $this->request($next, $deadline, followUp: $round > 0);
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
        $this->contextPending += count($gaps);
        $this->contextGaps += array_fill_keys($gaps, true);

        return [$read, $finished, $gaps];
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

    private function request(array $contexts, int $deadline, bool $followUp = false): array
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
