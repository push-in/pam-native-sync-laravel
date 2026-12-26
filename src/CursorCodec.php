<?php

declare(strict_types=1);

namespace Pam\Native\LaravelSync;

use InvalidArgumentException;

final readonly class CursorCodec
{
    /**
     * @param bool $acceptUnbound Also accept cursors signed before cursors
     *        were bound to subjects. Clients older than pam-native-sync 0.2.3
     *        never drop a rejected cursor, so rejecting those at once would
     *        stop every installed app from syncing; each accepted cursor is
     *        answered with a bound one.
     */
    public function __construct(private string $key, private bool $acceptUnbound = false)
    {
        if ($key === '') {
            throw new InvalidArgumentException('The sync cursor key cannot be empty.');
        }
    }

    /**
     * The signature covers the subject, so a cursor only resumes the feed of
     * the account it was issued to.
     */
    public function encode(int $sequence, string $subject): string
    {
        if ($subject === '') {
            throw new InvalidArgumentException('A sync cursor needs a subject.');
        }
        $payload = $this->base64Url((string) max(0, $sequence));
        return $payload.'.'.$this->signature($payload, $subject);
    }

    /**
     * A cursor issued to another subject, tampered with, signed with another
     * key or issued before cursors were bound to subjects is invalid.
     */
    public function decode(?string $cursor, string $subject): int
    {
        if ($cursor === null || $cursor === '') return 0;
        $parts = explode('.', $cursor, 2);
        if ($subject === '' || count($parts) !== 2 || !$this->signed($parts[0], $parts[1], $subject)) {
            throw new InvalidArgumentException('Invalid or expired sync cursor.');
        }
        $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if ($decoded === false || preg_match('/^(0|[1-9][0-9]*)$/D', $decoded) !== 1) throw new InvalidArgumentException('Invalid sync cursor payload.');
        return (int) $decoded;
    }

    private function signed(string $payload, string $signature, string $subject): bool
    {
        if (hash_equals($this->signature($payload, $subject), $signature)) return true;

        return $this->acceptUnbound
            && hash_equals($this->base64Url(hash_hmac('sha256', $payload, $this->key, true)), $signature);
    }

    private function signature(string $payload, string $subject): string
    {
        // The payload is base64url, so it never contains the "." separator.
        return $this->base64Url(hash_hmac('sha256', $payload.'.'.$subject, $this->key, true));
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
