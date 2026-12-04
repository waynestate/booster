<?php

declare(strict_types=1);

namespace Waynestate\Booster\Tests;

use Waynestate\Booster\Run\FloorFollowUps;

final class ParityHintTest extends TestCase
{
    public function test_without_parity_json_the_hint_starts_with_parity_init(): void
    {
        $dir = $this->tempDir();

        self::assertSame(
            'Next: try the upgraded app on Citadel\'s own PHP 8.5 image before you deploy it with Parity (https://parity.apps.wayne.edu/): parity init writes parity.json from the folder (parity image list shows the PHP 8.5 images to put in it), then parity image get, parity up and parity test. Booster never runs it for you.',
            FloorFollowUps::parityHint($dir, '8.5'),
        );
    }

    public function test_with_parity_json_the_hint_skips_init(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/parity.json', '{"version": 1}');

        self::assertSame(
            'Next: try the upgraded app on Citadel\'s own PHP 8.4 image before you deploy it: parity image get, parity up, then parity test (Parity, https://parity.apps.wayne.edu/). Booster never runs it for you.',
            FloorFollowUps::parityHint($dir, '8.4'),
        );
    }
}
