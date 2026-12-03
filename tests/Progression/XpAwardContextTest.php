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
            'role_ids' => [],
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

    /** @param list<string> $roleIds */
    #[DataProvider('provideVoiceBaseAndRoleBonusCases')]
    public function testVoiceBaseAndRoleBonus(array $roleIds, bool $boosting, int $expected): void
    {
        $context = XpAwardContext::fromPayload('voice', ['boosting' => $boosting, 'role_ids' => $roleIds]);
        self::assertNotNull($context);
        self::assertSame($expected, $context->gain(15, [
            ['role_id' => '101', 'bonus_cents' => 25],
            ['role_id' => '102', 'bonus_cents' => 275],
        ]));
    }

    /** @return iterable<string, array{list<string>, bool, int}> */
    public static function provideVoiceBaseAndRoleBonusCases(): iterable
    {
        yield 'no bonus' => [[], false, 15];
        yield 'boost only' => [[], true, 38];
        yield 'small custom bonus' => [['101'], false, 19];
        yield 'large custom bonus' => [['102'], false, 56];
        yield 'highest matching bonus plus boost' => [['101', '102'], true, 79];
        yield 'unconfigured role' => [['103'], false, 15];
    }
}
