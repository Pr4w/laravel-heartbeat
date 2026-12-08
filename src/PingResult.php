<?php

namespace Pr4w\Heartbeat;

final readonly class PingResult
{
    private function __construct(
        /** HTTP status, or null when no response came back at all. */
        public ?int $status,
        public ?string $body,
        /** Why no response came back: timeout, DNS, refused connection... */
        public ?string $error,
    ) {}

    public static function response(int $status, string $body): self
    {
        return new self($status, $body, null);
    }

    public static function failure(string $error): self
    {
        return new self(null, null, $error);
    }

    /**
     * healthchecks.io answers 200 to everything it receives, and says what it
     * did in the body: "OK" when the ping was recorded, "OK (not found)" for a
     * UUID that matches no check, "OK (rate limited)" when it ignored the ping.
     * Only the first one means the check heard us.
     */
    public function successful(): bool
    {
        return $this->status !== null
            && $this->status >= 200 && $this->status < 300
            && trim((string) $this->body) === 'OK';
    }
}
