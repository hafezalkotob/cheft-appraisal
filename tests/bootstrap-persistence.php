<?php

// Run from the Cheft host root. This bootstrap never loads the host application or .env.
$host = getcwd();
if (! is_file($host.'/vendor/autoload.php')) {
    throw new RuntimeException('Run persistence tests from a Cheft host with vendor/autoload.php.');
}
$loader = require $host.'/vendor/autoload.php';
$paths = [dirname(__DIR__).'/src'];
$loader->setPsr4('Cheft\\Appraisal\\', $paths);
