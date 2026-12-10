<?php

namespace CodeAdvisor\Review;

interface AiReviewer
{
    public function review(array $context): array;
}
