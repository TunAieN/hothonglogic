<?php

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\SupportWalletFixture;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');
$app->make(Kernel::class)->bootstrap();
$fixture = SupportWalletFixture::create('reviewed');
$dir = dirname(__DIR__, 2).'/.codex-artifacts/support-center-20261204';
file_put_contents($dir.'/browser-fixture.json', json_encode($fixture));
echo 'Created isolated QA fixture. Case #'.$fixture['case_id'].'; credentials in protected artifact directory.'.PHP_EOL;
