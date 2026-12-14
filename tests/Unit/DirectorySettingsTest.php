<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\DirectorySettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * config.php mistakes stop the directory at boot with a message that names the setting.
 */
final class DirectorySettingsTest extends TestCase
{
    #[DataProvider('relativeUrls')]
    public function testThePublicUrlMustBeAbsolute(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('DIRECTORY_PUBLIC_URL must be an absolute URL.');
        self::settings($url, null);
    }

    public static function relativeUrls(): iterable
    {
        yield 'host without scheme' => ['directory.aloha.social'];
        yield 'path only' => ['/directory'];
        yield 'empty' => [''];
        yield 'unparseable' => ['https://'];
    }

    #[DataProvider('notAnObject')]
    public function testThresholdsMustBeAnArray(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The thresholds in config.php must be an array.');
        self::settings('https://d.example.org', $json);
    }

    public static function notAnObject(): iterable
    {
        yield 'number' => ['5'];
        yield 'string' => ['"stale_after_hours=3"'];
        yield 'null' => ['null'];
    }

    #[DataProvider('notANumber')]
    public function testEveryThresholdMustBeANumber(string $json): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Threshold "stale_after_hours" must be a number.');
        self::settings('https://d.example.org', $json);
    }

    public static function notANumber(): iterable
    {
        yield 'numeric string' => ['{"stale_after_hours":"3"}'];
        yield 'boolean' => ['{"stale_after_hours":true}'];
        yield 'null' => ['{"stale_after_hours":null}'];
        yield 'list' => ['{"stale_after_hours":[3]}'];
    }

    public function testFractionalThresholdsAreKeptForFloatAndTruncatedForInt(): void
    {
        $settings = self::settings('https://d.example.org', '{"fairness_tolerance_percent":150.5}');

        self::assertSame(150.5, $settings->float('fairness_tolerance_percent'));
        self::assertSame(150, $settings->int('fairness_tolerance_percent'));
        self::assertSame(25.0, $settings->float('fairness_min_balance_percent'), 'defaults read as float too');
    }

    public function testAskingForASettingThatDoesNotExistIsAProgrammingError(): void
    {
        $settings = self::settings('https://d.example.org', null);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Unknown directory setting "stale_after_hour".');
        $settings->int('stale_after_hour');
    }

    private static function settings(string $publicUrl, ?string $thresholds): DirectorySettings
    {
        return new DirectorySettings($publicUrl, 'aloha', '0.27.0', '/tmp', null, $thresholds);
    }
}
