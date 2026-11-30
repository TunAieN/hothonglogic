<?php

use PHPUnit\TextUI\Application;

require dirname(__DIR__).'/vendor/autoload.php';

exit((new Application)->run($_SERVER['argv']));
