<?php
declare(strict_types=1);

use App\Kernel;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'mysql://phpstan@127.0.0.1:3306/phpstan?serverVersion=8.0.32&charset=utf8mb4';
new Dotenv()->bootEnv(dirname(__DIR__, 2).'/.env');

$kernel = new Kernel('dev', true);
$kernel->boot();

return $kernel->getContainer()->get('doctrine')->getManager();
