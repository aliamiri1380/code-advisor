<?php

namespace CodeAdvisor\Review;

use GuzzleHttp\Promise\PromiseInterface;

interface ConcurrentAiReviewer extends AiReviewer
{
    public function reviewAsync(array $context, float $timeout): PromiseInterface;
}
