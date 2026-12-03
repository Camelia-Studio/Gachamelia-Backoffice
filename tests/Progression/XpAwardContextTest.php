<?php

declare(strict_types=1);

namespace App\Tests\Progression;

use App\Progression\XpAwardContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class XpAwardContextTest extends TestCase
{
    #[DataProvider('provideSeparatelyRoundedActivityAndLengthCoefficientsCases')]
    public function testSeparatelyRoundedActivityAndLengthCoefficients(int $length, int $count, int $expected): void
    {
        $context = XpAwardContext::fromPayload('message', [
            'boosting' => false,
            'donor_tier' => 0,
            'message_length' => $length,
            'channel_message_count' => $count,
        ]);

        self::assertNotNull($context);
        self::assertSame($expected, $context->gain(100));
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function provideSeparatelyRoundedActivityAndLengthCoefficientsCases(): iterable
    {
        yield 'new channel' => [1, 0, 399];
        yield 'linear boundary' => [100, 100, 200];
        yield 'first reciprocal' => [101, 101, 198];
        yield 'rounds each reciprocal before adding' => [128, 128, 156];
        yield 'last reciprocal and floor' => [285, 286, 70];
    }

    #[DataProvider('provideVoiceBaseAndDonorBoostCases')]
    public function testVoiceBaseAndDonorBoost(int $tier, bool $boosting, int $expected): void
    {
        $context = XpAwardContext::fromPayload('voice', ['boosting' => $boosting, 'donor_tier' => $tier]);
        self::assertNotNull($context);
        self::assertSame($expected, $context->gain(15));
    }

    /** @return iterable<string, array{int, bool, int}> */
    public static function provideVoiceBaseAndDonorBoostCases(): iterable
    {
        yield 'no bonus' => [0, false, 15];
        yield 'boost only' => [0, true, 38];
        yield 'potionnier' => [1, false, 32];
        yield 'pixel artiste' => [2, false, 33];
        yield 'joueur engagé' => [3, false, 38];
        yield 'gardien de la sagesse plus boost' => [4, true, 68];
    }
}
