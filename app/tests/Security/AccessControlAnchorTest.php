<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Tests\Support\PayloadCode\PayloadCodeKernel;
use App\Tests\Support\TestUserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Enforces the SECURITY.md access_control invariants across every rule in security.yaml:
 * - the final catch-all rule closes ^/api to ROLE_ADMIN;
 * - every rule above it is anchored with ^ and $ and covered by an adjacent-segment probe;
 * - an extra path segment next to any PUBLIC_ACCESS or ROLE_PLAYER rule falls through to
 *   ^/api (401 for anonymous, 403 for ROLE_PLAYER, 200 for ROLE_ADMIN on the probe route).
 */
final class AccessControlAnchorTest extends WebTestCase
{
    private const string USER_PREFIX = 'anchor_all';

    /**
     * Maps every access_control rule above ^/api in config/packages/security.yaml to one or
     * more concrete base paths that match the rule. The probe appends "/extra" to each base
     * path and verifies that it falls through to the ROLE_ADMIN catch-all.
     *
     * @var array<string, list<string>>
     */
    private const array RULE_BASE_PATHS = [
        '^/api/login$' => ['/api/login'],
        '^/api/login/success$' => ['/api/login/success'],
        '^/api/register$' => ['/api/register'],
        '^/api/health$' => ['/api/health'],
        '^/api/ready$' => ['/api/ready'],
        '^/api/client-logs$' => ['/api/client-logs'],
        '^/api/logout$' => ['/api/logout'],
        '^/api/invite/join/[^/]+$' => ['/api/invite/join/00000000-0000-4000-8000-000000000000'],
        '^/api/player/current-game$' => ['/api/player/current-game'],
        '^/api/player/games/\d+/seat$' => ['/api/player/games/1/seat'],
        '^/api/player/profile$' => ['/api/player/profile'],
        '^/api/player/\d+/profile$' => ['/api/player/1/profile'],
        '^/api/player/\d+/avatar$' => ['/api/player/1/avatar'],
        '^/api/doc(\.json)?$' => ['/api/doc', '/api/doc.json'],
    ];

    /**
     * @param array<mixed, mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new PayloadCodeKernel('test', true);
    }

    public function testEveryAccessControlRuleAboveCatchAllIsAnchoredAndCovered(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/security.yaml');
        self::assertIsArray($config);
        $security = $config['security'] ?? null;
        self::assertIsArray($security);
        $rules = $security['access_control'] ?? null;
        self::assertIsArray($rules);
        self::assertNotEmpty($rules);

        $lastRule = $rules[array_key_last($rules)];
        self::assertIsArray($lastRule);
        self::assertSame('^/api', $lastRule['path'] ?? null, 'The final access_control rule must close ^/api.');
        self::assertSame('ROLE_ADMIN', $lastRule['roles'] ?? null, 'The final ^/api rule must require ROLE_ADMIN.');

        $narrowRules = array_slice($rules, 0, -1);
        $configuredPaths = [];
        foreach ($narrowRules as $rule) {
            self::assertIsArray($rule);
            $path = $rule['path'] ?? null;
            self::assertIsString($path);
            self::assertStringStartsWith('^/api/', $path, sprintf('Access-control rule "%s" must be anchored at ^/api/.', $path));
            self::assertStringEndsWith('$', $path, sprintf('Access-control rule "%s" must be anchored with $.', $path));
            $configuredPaths[] = $path;
        }

        $coveredPaths = array_keys(self::RULE_BASE_PATHS);
        self::assertSame([], array_values(array_diff($configuredPaths, $coveredPaths)), 'These security.yaml access_control rules are missing from AccessControlAnchorTest.');
        self::assertSame([], array_values(array_diff($coveredPaths, $configuredPaths)), 'These AccessControlAnchorTest entries no longer exist in security.yaml.');

        foreach (self::RULE_BASE_PATHS as $pattern => $basePaths) {
            foreach ($basePaths as $basePath) {
                self::assertSame(
                    1,
                    preg_match('#'.$pattern.'#', $basePath),
                    sprintf('Base path "%s" does not match rule "%s".', $basePath, $pattern),
                );
                self::assertSame(
                    0,
                    preg_match('#'.$pattern.'#', $basePath.'/extra'),
                    sprintf('Adjacent path "%s/extra" must not match rule "%s".', $basePath, $pattern),
                );
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adjacentPathsProvider(): iterable
    {
        foreach (self::RULE_BASE_PATHS as $basePaths) {
            foreach ($basePaths as $basePath) {
                $adjacentPath = $basePath.'/extra';
                yield $adjacentPath => [$adjacentPath];
            }
        }
    }

    #[DataProvider('adjacentPathsProvider')]
    public function testAdjacentPathFallsThroughToAdminOnlyRule(string $adjacentPath): void
    {
        $client = self::createClient();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = TestUserFactory::create($entityManager, self::USER_PREFIX, 'player', ['ROLE_PLAYER']);
        $admin = TestUserFactory::create($entityManager, self::USER_PREFIX, 'admin', ['ROLE_ADMIN']);
        $entityManager->flush();

        $client->request(Request::METHOD_GET, $adjacentPath);
        self::assertResponseStatusCodeSame(
            Response::HTTP_UNAUTHORIZED,
            sprintf('Anonymous GET %s should fall through to ^/api and return 401.', $adjacentPath),
        );

        $client->loginUser($player);
        $client->request(Request::METHOD_GET, $adjacentPath);
        self::assertResponseStatusCodeSame(
            Response::HTTP_FORBIDDEN,
            sprintf('Player GET %s should fall through to ^/api and return 403.', $adjacentPath),
        );

        $client->loginUser($admin);
        $client->request(Request::METHOD_GET, $adjacentPath);
        self::assertResponseStatusCodeSame(
            Response::HTTP_OK,
            sprintf('Admin GET %s should reach the probe controller with 200.', $adjacentPath),
        );
    }
}
