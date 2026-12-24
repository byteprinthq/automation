<?php

declare(strict_types=1);

namespace Automation;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Something that cannot be done. The message is a word; every language has a sentence for it under "stops". */
final class Refused extends RuntimeException
{
    /** @param array<string, string|int> $about what the sentence names; "step" is the place of the step it is about, from 0 */
    public function __construct(string $word, public readonly int $status = 422, public readonly array $about = [])
    {
        parent::__construct($word);
    }

    /** The panel shows it by itself wherever a route throws it. */
    public function render(): JsonResponse
    {
        return new JsonResponse(['stop' => $this->getMessage(), 'about' => (object) $this->about], $this->status);
    }

    /** Expected, so it does not belong into the log. */
    public function report(): bool
    {
        return true;
    }
}
