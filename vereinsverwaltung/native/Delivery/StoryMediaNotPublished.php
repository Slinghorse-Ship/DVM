<?php declare(strict_types=1);
namespace Kulturhus\Native\Delivery;

/** The Instagram media creation step failed before any public publish call. */
final class StoryMediaNotPublished extends \RuntimeException
{
    public function __construct(
        private readonly bool $retryable,
        private readonly int $attempt = 1,
        public readonly string $reason = 'story_media_failed',
    ) {
        parent::__construct('Instagram hat das Story-Medium nicht bestätigt.');
    }

    public function atAttempt(int $attempt): self
    {
        return new self($this->retryable,$attempt,$this->reason);
    }

    public function nextAttempt(): ?int
    {
        return $this->retryable && $this->attempt < 3 ? $this->attempt + 1 : null;
    }
}
