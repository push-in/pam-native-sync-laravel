<?php

declare(strict_types=1);

namespace Pam\Native\LaravelSync\Tests;

use InvalidArgumentException;
use Pam\Native\LaravelSync\CursorCodec;
use PHPUnit\Framework\TestCase;

final class CursorCodecTest extends TestCase
{
    public function testCursorRoundTripsForItsSubject(): void
    {
        $codec = new CursorCodec('key');

        $this->assertSame(42, $codec->decode($codec->encode(42, 'user-1'), 'user-1'));
        $this->assertSame(0, $codec->decode(null, 'user-1'));
        $this->assertSame(0, $codec->decode('', 'user-1'));
    }

    public function testCursorOfAnotherSubjectIsInvalid(): void
    {
        $codec = new CursorCodec('key');

        $this->expectException(InvalidArgumentException::class);
        $codec->decode($codec->encode(42, 'user-1'), 'user-2');
    }

    public function testSubjectsSharingAPrefixDoNotShareCursors(): void
    {
        $codec = new CursorCodec('key');

        $this->expectException(InvalidArgumentException::class);
        $codec->decode($codec->encode(7, 'user-1'), 'user-10');
    }

    public function testCursorNeedsASubject(): void
    {
        $codec = new CursorCodec('key');

        $this->expectException(InvalidArgumentException::class);
        $codec->encode(1, '');
    }

    public function testNoSubjectCannotResumeACursor(): void
    {
        $codec = new CursorCodec('key');

        $this->expectException(InvalidArgumentException::class);
        $codec->decode($codec->encode(1, 'user-1'), '');
    }

    public function testUnboundCursorNeedsTheTransitionSwitch(): void
    {
        $payload = rtrim(strtr(base64_encode('5'), '+/', '-_'), '=');
        $unbound = $payload.'.'.rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, 'key', true)), '+/', '-_'), '=');

        $this->assertSame(5, (new CursorCodec('key', acceptUnbound: true))->decode($unbound, 'user-1'));
        $this->expectException(InvalidArgumentException::class);
        (new CursorCodec('key'))->decode($unbound, 'user-1');
    }

    public function testTransitionSwitchDoesNotOpenBoundCursorsToOtherSubjects(): void
    {
        $codec = new CursorCodec('key', acceptUnbound: true);

        $this->expectException(InvalidArgumentException::class);
        $codec->decode($codec->encode(42, 'user-1'), 'user-2');
    }
}
