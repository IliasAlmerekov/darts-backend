<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Dto\PlayerProfileDoubleDto;
use App\Dto\PlayerProfileFieldHitsDto;
use App\Exception\Persistence\ConcurrentChangeException;
use App\Tests\Support\DevFunctionalKernel;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionParameter;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * The generated OpenAPI document (/api/doc.json) is a contract with the frontend. It must
 * list the methods the routes accept, leave out body fields the API view subscriber strips,
 * and document the error statuses the code can return.
 *
 * @phpstan-type OpenApiLeaf array{
 *     type?: string,
 *     format?: string,
 *     description?: string,
 *     nullable?: bool,
 *     deprecated?: bool,
 *     enum?: list<mixed>,
 *     example?: mixed,
 *     default?: mixed,
 *     minimum?: int|float,
 *     maximum?: int|float,
 *     minLength?: int,
 *     minItems?: int,
 *     maxItems?: int,
 *     '$ref'?: string,
 *     required?: list<string>,
 *     properties?: array<string, array{description?: string, example?: mixed, enum?: list<mixed>, type?: string, '$ref'?: string}>,
 * }
 * @phpstan-type OpenApiField array{
 *     type?: string,
 *     format?: string,
 *     description?: string,
 *     nullable?: bool,
 *     deprecated?: bool,
 *     enum?: list<mixed>,
 *     example?: mixed,
 *     default?: mixed,
 *     minimum?: int|float,
 *     maximum?: int|float,
 *     minLength?: int,
 *     minItems?: int,
 *     maxItems?: int,
 *     '$ref': string,
 *     required?: list<string>,
 *     items: OpenApiLeaf,
 *     properties: array<string, OpenApiLeaf>,
 *     oneOf: list<OpenApiLeaf>,
 * }
 * @phpstan-type OpenApiProperty array{
 *     type?: string,
 *     format?: string,
 *     description?: string,
 *     nullable?: bool,
 *     deprecated?: bool,
 *     enum?: list<mixed>,
 *     example?: mixed,
 *     default?: mixed,
 *     minimum?: int|float,
 *     maximum?: int|float,
 *     minLength?: int,
 *     minItems?: int,
 *     maxItems?: int,
 *     '$ref': string,
 *     items: OpenApiLeaf,
 *     properties: array<string, OpenApiField>,
 *     required?: list<string>,
 *     oneOf: list<OpenApiLeaf>,
 *     allOf?: list<OpenApiLeaf>,
 *     anyOf?: list<OpenApiLeaf>,
 *     additionalProperties?: mixed,
 * }
 * @phpstan-type OpenApiResponse array{
 *     description: string,
 *     content: array<string, array{schema: OpenApiProperty, example?: mixed, examples: array<string, array{value: mixed}>}>,
 *     headers: array<string, array<string, mixed>>,
 * }
 * @phpstan-type OpenApiParameter array{
 *     name: string,
 *     in: string,
 *     required?: bool,
 *     description: string,
 *     schema: OpenApiProperty,
 * }
 * @phpstan-type OpenApiOperation array{
 *     summary?: string,
 *     description: string,
 *     tags: list<string>,
 *     parameters: list<OpenApiParameter>,
 *     requestBody: array{required?: bool, content: array<string, array{schema: OpenApiProperty}>},
 *     responses: array<int|string, OpenApiResponse>,
 *     security?: list<array<string, list<string>>>,
 * }
 * @phpstan-type OpenApiDocument array{
 *     openapi?: string,
 *     info?: array<string, mixed>,
 *     paths: array<string, array<string, OpenApiOperation>>,
 *     components: array{schemas: array<string, OpenApiProperty>},
 * }
 */
final class OpenApiDocumentTest extends WebTestCase
{
    /**
     * Routes whose service call chain reaches GameAccessService::assertAdmin().
     */
    private const array GUARDED_ROUTES = [
        'app_game_start',
        'app_game_settings',
        'app_game_settings_read',
        'app_game_finish',
        'app_game_reopen',
        'app_game_finished',
        'app_game_state',
        'app_game_abort',
        'room_rematch',
        'app_game_throw_delta',
        'app_game_throw_undo_delta',
        'create_invitation',
    ];

    /** @var OpenApiDocument|null */
    private ?array $document = null;

    /**
     * @param array<mixed> $options
     */
    #[Override]
    protected static function createKernel(array $options = []): KernelInterface
    {
        return new DevFunctionalKernel('dev', true);
    }

    public function testEveryDocumentedMethodIsAcceptedByItsRoute(): void
    {
        $offences = [];
        foreach ($this->operations() as [$path, $method]) {
            $route = $this->routeFor($path, $method);
            if (null === $route || [] === $route['methods']) {
                $offences[] = strtoupper($method).' '.$path;
            }
        }

        self::assertSame([], $offences, 'Operations that no route with explicit methods accepts.');
    }

    public function testAvatarDocumentsImagesAndErrors(): void
    {
        $operation = $this->document()['paths']['/api/player/{id}/avatar']['get'];
        self::assertArrayHasKey('image/png', $operation['responses']['200']['content']);
        self::assertArrayHasKey('image/jpeg', $operation['responses']['200']['content']);
        self::assertArrayHasKey('304', $operation['responses']);
        foreach (['404', '503'] as $status) {
            self::assertSame('#/components/schemas/ApiError', $operation['responses'][$status]['content']['application/json']['schema']['$ref']);
        }
    }

    public function testClientLogsDocumentsPlainTextBodyAndOnlyTheNoContentAnswer(): void
    {
        $operation = $this->valueAt($this->document(), 'paths', '/api/client-logs', 'post');
        foreach (['application/json', 'text/plain'] as $mediaType) {
            self::assertSame('#/components/schemas/ClientLogEntryRequest', $this->valueAt($operation, 'requestBody', 'content', $mediaType, 'schema', '$ref'));
        }
        $responses = $this->valueAt($operation, 'responses');
        self::assertIsArray($responses);
        self::assertSame([204], array_keys($responses));
        $noContent = $this->valueAt($responses, '204');
        self::assertIsArray($noContent);
        self::assertArrayNotHasKey('content', $noContent);
        self::assertIsString($noContent['description'] ?? null);
        self::assertStringContainsString('`CROSS_ORIGIN_REQUEST`', $noContent['description']);
        self::assertSame([], $this->valueAt($operation, 'security'));
        self::assertSame(['level', 'event', 'occurredAt'], $this->valueAt($this->document(), 'components', 'schemas', 'ClientLogEntryRequest', 'required'));
    }

    public function testRematchAndInvitationDocumentTheSharedNotFoundBody(): void
    {
        $paths = $this->document()['paths'];

        foreach ([$paths['/api/room/{id}/rematch']['post'], $paths['/api/invite/create/{id}']['post']] as $operation) {
            self::assertSame('#/components/schemas/ApiError', $operation['responses']['404']['content']['application/json']['schema']['$ref'] ?? null);
        }
    }

    public function testEveryGameIdRouteDocumentsGameNotFound(): void
    {
        $offences = [];
        foreach ($this->operations() as [$path, $method]) {
            if (1 !== preg_match('#^/api/(game/\{gameId\}|invite/create/\{id\}|room/\{id\}|player/games/\{gameId\})#', $path)) {
                continue;
            }

            $notFound = $this->document()['paths'][$path][$method]['responses']['404'] ?? [];
            if (!str_contains($notFound['description'] ?? '', '`GAME_NOT_FOUND`')
                || '#/components/schemas/ApiError' !== ($notFound['content']['application/json']['schema']['$ref'] ?? null)) {
                $offences[] = strtoupper($method).' '.$path;
            }
        }

        self::assertSame([], $offences, 'Game id routes whose 404 does not name GAME_NOT_FOUND in the ApiError body.');
    }

    /**
     * #302: throw and undo take an optional If-Match and document GAME_STATE_VERSION_MISMATCH with its stateVersion field.
     */
    public function testThrowAndUndoDocumentIfMatchAndTheVersionMismatch(): void
    {
        foreach (['post', 'delete'] as $method) {
            $operation = $this->document()['paths']['/api/game/{gameId}/throw/delta'][$method];
            $ifMatch = array_values(array_filter($operation['parameters'], static fn (array $parameter): bool => 'If-Match' === $parameter['name']));
            self::assertCount(1, $ifMatch, $method);
            self::assertSame('header', $ifMatch[0]['in']);
            self::assertFalse($ifMatch[0]['required'] ?? false);

            $conflict = $operation['responses']['409'];
            self::assertStringContainsString('`GAME_STATE_VERSION_MISMATCH`', $conflict['description'], $method);
            self::assertStringContainsString('`CONCURRENT_CHANGE`', $conflict['description'], $method);
            self::assertSame('#/components/schemas/ThrowConflict', $conflict['content']['application/json']['schema']['$ref'] ?? null, $method);
            $schema = $this->document()['components']['schemas']['ThrowConflict'];
            self::assertSame(['success', 'error', 'message'], $schema['required'] ?? null, $method);
            self::assertSame('string', $schema['properties']['stateVersion']['type'] ?? null, $method);
        }
    }

    public function testRoomLeaveNamesBothNotFoundCodesAndNoSignedInFallback(): void
    {
        $operation = $this->document()['paths']['/api/room/{id}']['delete'];
        $playerId = array_values(array_filter($operation['parameters'], static fn (array $parameter): bool => 'playerId' === $parameter['name']))[0];

        self::assertStringNotContainsString('authentifizierte', $playerId['description']);
        self::assertStringContainsString('REQUEST_PLAYER_ID_REQUIRED', $playerId['description']);
        self::assertStringContainsString('GAME_NOT_FOUND', $operation['responses']['404']['description']);
        self::assertStringContainsString('GAME_PLAYER_NOT_FOUND', $operation['responses']['404']['description']);
        self::assertSame('#/components/schemas/ApiError', $operation['responses']['404']['content']['application/json']['schema']['$ref'] ?? null);
    }

    /**
     * Most payloads fail validation with 422; registration keeps its 400 (#52).
     */
    public function testEveryRequestPayloadOperationDocumentsItsValidationStatus(): void
    {
        $offences = [];
        foreach ($this->operations() as [$path, $method, $operation]) {
            $route = $this->routeFor($path, $method);
            $status = null !== $route ? $this->payloadValidationStatus($route['controller']) : null;
            if (null !== $status && !isset($operation['responses'][(string) $status])) {
                $offences[] = sprintf('%s %s (%d)', strtoupper($method), $path, $status);
            }
        }

        self::assertSame([], $offences);
    }

    /**
     * A payload operation answers a body that is not valid JSON with 400 REQUEST_INVALID_JSON_BODY,
     * and its 400 documents the error body.
     */
    public function testEveryRequestPayloadOperationDocumentsTheInvalidJsonCode(): void
    {
        $offences = [];
        foreach ($this->operations() as [$path, $method, $operation]) {
            $route = $this->routeFor($path, $method);
            if (null === $route || null === $this->payloadValidationStatus($route['controller'])) {
                continue;
            }
            $response400 = $operation['responses']['400'] ?? null;
            $description = $response400['description'] ?? '';
            $schema = $response400['content']['application/json']['schema'] ?? [];
            if (!str_contains($description, 'REQUEST_INVALID_JSON_BODY') || [] === $schema) {
                $offences[] = strtoupper($method).' '.$path;
            }
        }

        self::assertSame([], $offences);
    }

    /**
     * #262: a #[MapQueryParameter] value that does not map answers 400 with the shared error body.
     */
    public function testEveryQueryParameterOperationDocumentsItsBadRequestBody(): void
    {
        $offences = [];
        $seen = 0;
        foreach ($this->operations() as [$path, $method, $operation]) {
            $route = $this->routeFor($path, $method);
            if (null === $route || !$this->bindsQueryParameter($route['controller'])) {
                continue;
            }
            ++$seen;
            if ('#/components/schemas/ApiError' !== ($operation['responses']['400']['content']['application/json']['schema']['$ref'] ?? null)) {
                $offences[] = strtoupper($method).' '.$path;
            }
        }

        self::assertSame([], $offences);
        self::assertGreaterThan(0, $seen);
    }

    /**
     * ADR 0006: the 422 body is documented once and every payload operation references it.
     */
    public function testEveryRequestPayloadOperationReferencesTheValidationBody(): void
    {
        $ref = '#/components/schemas/RequestValidationFailed';
        $offences = [];
        $seen = 0;
        foreach ($this->operations() as [$path, $method, $operation]) {
            $route = $this->routeFor($path, $method);
            if (null === $route || Response::HTTP_UNPROCESSABLE_ENTITY !== $this->payloadValidationStatus($route['controller'])) {
                continue;
            }
            ++$seen;
            $schema = $operation['responses']['422']['content']['application/json']['schema'] ?? [];
            $refs = [$schema['$ref'] ?? null, ...array_column($schema['anyOf'] ?? [], '$ref')];
            if (!in_array($ref, $refs, true)) {
                $offences[] = strtoupper($method).' '.$path;
            }
        }

        self::assertSame([], $offences);
        self::assertGreaterThan(0, $seen);

        $body = $this->document()['components']['schemas']['RequestValidationFailed'];
        self::assertSame(['success', 'error', 'message', 'violations'], $body['required'] ?? null);
        self::assertSame(['REQUEST_VALIDATION_FAILED'], $body['properties']['error']['enum'] ?? null);
        self::assertSame(['field', 'code', 'message'], $body['properties']['violations']['items']['required'] ?? null);
    }

    public function testEveryGuardedOperationDocuments403(): void
    {
        $offences = [];
        $seen = [];
        foreach ($this->operations() as [$path, $method, $operation]) {
            $route = $this->routeFor($path, $method);
            if (null === $route || !in_array($route['name'], self::GUARDED_ROUTES, true)) {
                continue;
            }
            $seen[] = $route['name'];
            if (!isset($operation['responses']['403'])) {
                $offences[] = strtoupper($method).' '.$path;
            }
        }

        self::assertSame([], $offences);
        self::assertEqualsCanonicalizing(self::GUARDED_ROUTES, array_unique($seen), 'Every guarded route is documented.');
    }

    public function testLoginDocuments401AndLogoutItsResponse(): void
    {
        $paths = $this->document()['paths'];

        foreach ([['post', '401'], ['post', '429'], ['get', '401']] as [$method, $code]) {
            $loginResponse = $paths['/api/login'][$method]['responses'][$code];
            self::assertSame(
                '#/components/schemas/ApiError',
                $loginResponse['content']['application/json']['schema']['$ref'] ?? null,
                strtoupper($method).' /api/login '.$code,
            );
        }
        self::assertStringNotContainsString('last_username', (string) json_encode($paths['/api/login']['post']['responses']['401']));
        self::assertArrayHasKey('429', $paths['/api/register']['post']['responses']);
        $loginSuccess401 = $paths['/api/login/success']['get']['responses']['401'];
        self::assertSame(
            '#/components/schemas/ApiError',
            $loginSuccess401['content']['application/json']['schema']['$ref'] ?? null,
        );
        $guestConflict = $paths['/api/room/{id}/guest']['post']['responses']['409'];
        self::assertArrayHasKey('suggestions', $guestConflict['content']['application/json']['schema']['properties']);
        self::assertArrayNotHasKey('default', $paths['/api/logout']['post']['responses']);
        self::assertArrayHasKey('204', $paths['/api/logout']['post']['responses']);
        self::assertSame([204], array_keys($paths['/api/logout']['post']['responses']));
        self::assertArrayNotHasKey('content', $paths['/api/logout']['post']['responses']['204']);
    }

    public function testCsrfEndpointIsGoneAndTheCrossOriginCodeIsDocumented(): void
    {
        $document = $this->document();
        $loginSchema = $document['paths']['/api/login']['post']['requestBody']['content']['application/x-www-form-urlencoded']['schema'];

        self::assertArrayNotHasKey('/api/csrf', $document['paths']);
        self::assertStringContainsString('`CROSS_ORIGIN_REQUEST`', $document['components']['schemas']['ApiError']['properties']['error']['description'] ?? '');
        self::assertSame('csrf-token', $loginSchema['properties']['_csrf_token']['enum'][0] ?? null);
        self::assertSame(['_username', '_password', '_csrf_token'], $loginSchema['required'] ?? null);
    }

    public function testEveryForbiddenResponseNamesAccessDeniedAndUsesTheErrorSchema(): void
    {
        $checked = 0;
        foreach ($this->document()['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                $forbidden = $operation['responses']['403'] ?? null;
                if (null === $forbidden) {
                    continue;
                }
                ++$checked;
                $label = strtoupper($method).' '.$path;
                self::assertStringContainsString('`ACCESS_DENIED`', $forbidden['description'], $label);
                self::assertSame('#/components/schemas/ApiError', $forbidden['content']['application/json']['schema']['$ref'] ?? null, $label);
            }
        }
        self::assertGreaterThan(0, $checked);
    }

    public function testRegisterDocumentsTheRequestDtoAndTheSixCharacterPasswordMinimum(): void
    {
        $document = $this->document();
        $ref = $document['paths']['/api/register']['post']['requestBody']['content']['application/json']['schema']['$ref'];

        self::assertSame('#/components/schemas/RegistrationRequest', $ref);
        $body = $document['components']['schemas']['RegistrationRequest'];
        self::assertEqualsCanonicalizing(['email', 'username', 'plainPassword'], $body['required'] ?? []);
        self::assertSame(6, $body['properties']['plainPassword']['minLength'] ?? null);
    }

    public function testRegisterDocumentsTheCompanyEmailDomain(): void
    {
        $document = $this->document();
        $email = $document['components']['schemas']['RegistrationRequest']['properties']['email'];
        $responses = $document['paths']['/api/register']['post']['responses'];

        self::assertStringContainsString('`db-n.com`', $email['description'] ?? '');
        self::assertSame('alice@db-n.com', $email['example'] ?? null);
        self::assertStringContainsString('EMAIL_DOMAIN_NOT_ALLOWED', $responses['422']['description']);
        self::assertStringContainsString('EMAIL_DOMAIN_NOT_ALLOWED', $email['description'] ?? '');
        self::assertSame('alice@db-n.com', $responses['201']['content']['application/json']['schema']['properties']['email']['example'] ?? null);
    }

    public function testRegisterDocumentsErrorsInTheSharedBody(): void
    {
        $responses = $this->document()['paths']['/api/register']['post']['responses'];

        self::assertSame('#/components/schemas/RequestValidationFailed', $responses['422']['content']['application/json']['schema']['$ref']);
        self::assertSame('#/components/schemas/ApiError', $responses['400']['content']['application/json']['schema']['$ref']);
        self::assertStringContainsString('REQUEST_INVALID_JSON_BODY', $responses['400']['description']);
        foreach (['409', '429'] as $status) {
            $schema = $responses[$status]['content']['application/json']['schema'];
            self::assertSame(['success', 'error', 'message'], $schema['required'] ?? null);
            $example = $schema['properties']['message']['example'] ?? null;
            self::assertIsString($example);
            self::assertDoesNotMatchRegularExpression('/[äöüß]/u', $example);
        }
    }

    public function testRegisterDocumentsTheUnsupportedMediaType(): void
    {
        self::assertArrayHasKey('415', $this->document()['paths']['/api/register']['post']['responses']);
    }

    public function testRegisterDocumentsTheAccountExistsConflict(): void
    {
        $conflict = $this->document()['paths']['/api/register']['post']['responses']['409'];
        $schema = $conflict['content']['application/json']['schema'];

        self::assertSame(['success', 'error', 'message'], $schema['required'] ?? null);
        self::assertSame('REGISTRATION_ACCOUNT_EXISTS', $schema['properties']['error']['example'] ?? null);
    }

    public function testRegisterDocumentsTheLoginSuccessBodyAndTheRememberMeCookie(): void
    {
        $created = $this->document()['paths']['/api/register']['post']['responses']['201'];
        $schema = $created['content']['application/json']['schema'];

        self::assertSame(['success', 'roles', 'id', 'email', 'username', 'redirect'], $schema['required'] ?? null);
        self::assertArrayHasKey('gameId', $schema['properties']);
        self::assertSame(
            ['GAME_ALREADY_STARTED', 'GAME_JOIN_NOT_ALLOWED', 'GAME_ROOM_FULL', 'GAME_NOT_FOUND'],
            $schema['properties']['invitationError']['enum'] ?? null,
        );
        self::assertArrayNotHasKey('message', $schema['properties']);
        self::assertArrayHasKey('Set-Cookie', $created['headers']);
    }

    public function testFinishedDocuments409AndTheTypeDiscriminatorsAreLiterals(): void
    {
        $document = $this->document();

        self::assertArrayHasKey('409', $document['paths']['/api/game/{gameId}/finished']['get']['responses']);
        self::assertArrayNotHasKey('409', $document['paths']['/api/game/{gameId}/settings']['get']['responses']);

        $schemas = $document['components']['schemas'];
        self::assertSame(['full-state'], $schemas['GameResponseDto']['properties']['type']['enum'] ?? null);
        self::assertSame(['ack'], $schemas['ThrowAckDto']['properties']['type']['enum'] ?? null);
        self::assertSame(['ack'], $schemas['UndoAckDto']['properties']['type']['enum'] ?? null);
    }

    public function testRemovedRoutesHaveNoOperation(): void
    {
        $paths = $this->document()['paths'];
        $removed = [
            ['/api/game/settings', 'post'],
            ['/api/game/{gameId}/rematch/start', 'post'],
            ['/api/games/{gameId}', 'get'],
            ['/api/games/{gameId}/finished', 'get'],
        ];

        foreach ($removed as [$path, $method]) {
            self::assertArrayNotHasKey($method, $paths[$path] ?? [], strtoupper($method).' '.$path);
        }
    }

    public function testFinishAbortAndUndoDocumentTheirStatusConflicts(): void
    {
        $paths = $this->document()['paths'];
        $expected = [
            ['/api/game/{gameId}/finish', 'post', 'GAME_FINISH_NOT_ALLOWED'],
            ['/api/game/{gameId}/abort', 'patch', 'GAME_ABORT_NOT_ALLOWED'],
            ['/api/game/{gameId}/throw/delta', 'delete', 'GAME_THROW_NOT_ALLOWED'],
        ];

        foreach ($expected as [$path, $method, $errorCode]) {
            $conflict = $paths[$path][$method]['responses']['409'] ?? null;
            self::assertIsArray($conflict, $path);
            self::assertStringContainsString($errorCode, $conflict['description'], $path);
        }
    }

    /**
     * #255: a write whose transaction MySQL rolls back as a deadlock or lock wait timeout answers 409.
     */
    public function testEveryTransactionalWriteDocumentsTheConcurrentChangeConflict(): void
    {
        $paths = $this->document()['paths'];
        $writes = [
            ['/api/game/{gameId}/throw/delta', 'post'],
            ['/api/game/{gameId}/throw/delta', 'delete'],
            ['/api/game/{gameId}/start', 'post'],
            ['/api/game/{gameId}/finish', 'post'],
            ['/api/game/{gameId}/reopen', 'patch'],
            ['/api/game/{gameId}/abort', 'patch'],
            ['/api/game/{gameId}/settings', 'patch'],
            ['/api/room/create', 'post'],
            ['/api/room/{id}', 'delete'],
            ['/api/room/{id}/guest', 'post'],
            ['/api/room/{id}/positions', 'post'],
            ['/api/room/{id}/rematch', 'post'],
            ['/api/invite/create/{id}', 'post'],
            ['/api/login', 'post'],
            ['/api/login/success', 'get'],
            ['/api/register', 'post'],
        ];

        $offences = [];
        foreach ($writes as [$path, $method]) {
            $description = $paths[$path][$method]['responses']['409']['description'] ?? '';
            if (!str_contains($description, '`CONCURRENT_CHANGE`')) {
                $offences[] = strtoupper($method).' '.$path;
            }
        }

        self::assertSame([], $offences);
    }

    public function testInvitationRoutesTieTheSpentInvitationToARolledBackJoin(): void
    {
        $paths = $this->document()['paths'];
        $joinRollback = 'Rollt erst der Beitritt zum Spiel zurück';

        self::assertStringContainsString($joinRollback, $paths['/api/login']['post']['responses']['409']['description']);
        self::assertStringContainsString($joinRollback, $paths['/api/login/success']['get']['responses']['409']['description']);
        $register = $paths['/api/register']['post']['responses']['409']['description'];
        self::assertStringContainsString($joinRollback, $register);
        self::assertStringContainsString('Rollt schon das Anlegen des Kontos zurück, gibt es kein Konto, und die Registrierung kann wiederholt werden.', $register);
    }

    public function testCurrentGameDocumentsNullableFieldsAnd401And403(): void
    {
        $document = $this->document();

        $responses = $document['paths']['/api/player/current-game']['get']['responses'];
        self::assertArrayHasKey('200', $responses);
        self::assertArrayHasKey('401', $responses);
        self::assertArrayHasKey('403', $responses);
        $examples = $responses['200']['content']['application/json']['examples'];
        self::assertSame(['gameId' => 12, 'status' => 'lobby'], $examples['lobby']['value']);
        self::assertSame(['gameId' => null, 'status' => null], $examples['none']['value']);

        $schema = $document['components']['schemas']['CurrentGameResponseDto'];
        self::assertSame(['gameId', 'status'], $schema['required'] ?? null);
        $properties = $schema['properties'];
        self::assertSame(['gameId', 'status'], array_keys($properties));
        self::assertSame('integer', $properties['gameId']['type'] ?? null);
        self::assertTrue($properties['gameId']['nullable'] ?? false);
        self::assertSame('string', $properties['status']['type'] ?? null);
        self::assertTrue($properties['status']['nullable'] ?? false);
        self::assertSame(['lobby', 'started', null], $properties['status']['enum'] ?? null);
    }

    public function testGameSeatDocumentsExamplesSchemaAnd401And403And404(): void
    {
        $document = $this->document();

        $operation = $document['paths']['/api/player/games/{gameId}/seat']['get'];
        self::assertSame(['Player'], $operation['tags']);
        foreach (['200', '401', '403', '404'] as $status) {
            self::assertArrayHasKey($status, $operation['responses'], $status);
        }
        self::assertStringContainsString('GAME_NOT_FOUND', $operation['responses']['404']['description']);
        $examples = $operation['responses']['200']['content']['application/json']['examples'];
        self::assertSame(['gameId' => 12, 'status' => 'lobby', 'seated' => true], $examples['seated']['value']);
        self::assertSame(['gameId' => 12, 'status' => 'lobby', 'seated' => false], $examples['removed']['value']);
        self::assertIsArray($examples['finished']['value']);
        self::assertSame('finished', $examples['finished']['value']['status'] ?? null);
        self::assertIsArray($examples['aborted']['value']);
        self::assertSame('aborted', $examples['aborted']['value']['status'] ?? null);

        $schema = $document['components']['schemas']['GameSeatResponseDto'];
        self::assertSame(['gameId', 'status', 'seated'], $schema['required'] ?? null);
        $properties = $schema['properties'];
        self::assertSame(['gameId', 'status', 'seated'], array_keys($properties));
        self::assertSame('integer', $properties['gameId']['type'] ?? null);
        self::assertSame('boolean', $properties['seated']['type'] ?? null);
        self::assertSame(['lobby', 'started', 'finished', 'aborted'], $properties['status']['enum'] ?? null);
    }

    public function testProfileDocumentsResponseSchemaAnd401And403(): void
    {
        $document = $this->document();

        $operation = $document['paths']['/api/player/profile']['get'];
        self::assertSame(['Player'], $operation['tags']);
        foreach (['200', '401', '403'] as $status) {
            self::assertArrayHasKey($status, $operation['responses'], $status);
        }
        self::assertSame(
            '#/components/schemas/PlayerProfileResponseDto',
            $operation['responses']['200']['content']['application/json']['schema']['$ref']
        );

        $schemas = $document['components']['schemas'];
        self::assertSame(['stats', 'recentGames', 'registeredAt'], array_keys($schemas['PlayerProfileResponseDto']['properties']));
        $registeredAt = $schemas['PlayerProfileResponseDto']['properties']['registeredAt'];
        self::assertSame('string', $registeredAt['type'] ?? null);
        self::assertTrue($registeredAt['nullable'] ?? false);
        $stats = $schemas['PlayerProfileStatsDto']['properties'];
        self::assertSame(
            [
                'gamesPlayed', 'scoreAverage', 'wins', 'winRate', 'checkoutRate', 'checkoutHits', 'checkoutAttempts',
                'hitDistribution', 'hitDistributionByOutRule', 'mostHitSegment', 'favoriteDoubles', 'highestFinish',
            ],
            array_keys($stats)
        );
        self::assertSame('#/components/schemas/PlayerProfileFieldHitsDto', $stats['hitDistribution']['items']['$ref'] ?? null);
        self::assertSame(62, $stats['hitDistribution']['minItems'] ?? null);
        self::assertSame(62, $stats['hitDistribution']['maxItems'] ?? null);
        self::assertSame(
            '#/components/schemas/PlayerProfileHitDistributionByOutRuleDto',
            $stats['hitDistributionByOutRule']['$ref']
        );
        $byOutRule = $schemas['PlayerProfileHitDistributionByOutRuleDto'];
        self::assertNotEmpty($byOutRule['description'] ?? null);
        self::assertSame(['singleout', 'doubleout', 'tripleout'], array_keys($byOutRule['properties']));
        self::assertSame(['singleout', 'doubleout', 'tripleout'], $byOutRule['required'] ?? null);
        foreach ($byOutRule['properties'] as $outRule => $distribution) {
            self::assertSame('#/components/schemas/PlayerProfileFieldHitsDto', $distribution['items']['$ref'] ?? null, $outRule);
            self::assertSame(62, $distribution['minItems'] ?? null, $outRule);
            self::assertSame(62, $distribution['maxItems'] ?? null, $outRule);
        }
        $this->assertNullableReference('#/components/schemas/PlayerProfileMostHitSegmentDto', $stats['mostHitSegment']);
        self::assertSame('#/components/schemas/PlayerProfileDoubleDto', $stats['favoriteDoubles']['items']['$ref'] ?? null);
        $this->assertNullableReference('#/components/schemas/PlayerProfileFinishDto', $stats['highestFinish']);
        self::assertSame(['field', 'hits'], array_keys($schemas['PlayerProfileFieldHitsDto']['properties']));
        self::assertArrayNotHasKey('PlayerProfileSegmentHitsDto', $schemas);
        self::assertSame(['segment', 'hits', 'share'], array_keys($schemas['PlayerProfileMostHitSegmentDto']['properties']));
        self::assertSame(['double', 'hits', 'attempts', 'hitRate'], array_keys($schemas['PlayerProfileDoubleDto']['properties']));
        self::assertSame(['score', 'darts', 'throws'], array_keys($schemas['PlayerProfileFinishDto']['properties']));
        self::assertSame(PlayerProfileFieldHitsDto::FIELDS, $schemas['PlayerProfileFieldHitsDto']['properties']['field']['enum'] ?? null);
        self::assertSame(
            [...array_map(strval(...), range(1, 20)), 'BULL', 'BULLSEYE'],
            $schemas['PlayerProfileMostHitSegmentDto']['properties']['segment']['enum'] ?? null
        );
        self::assertSame(PlayerProfileDoubleDto::DOUBLES, $schemas['PlayerProfileDoubleDto']['properties']['double']['enum'] ?? null);
        foreach (['wins', 'winRate', 'checkoutRate', 'checkoutHits', 'checkoutAttempts', 'hitDistribution', 'mostHitSegment', 'favoriteDoubles', 'highestFinish'] as $field) {
            self::assertNotEmpty($stats[$field]['description'] ?? null, $field.' has no description');
        }
        self::assertSame(
            ['gameId', 'finishedAt', 'placement', 'roundAverage', 'participantsCount', 'participants'],
            array_keys($schemas['PlayerProfileGameDto']['properties'])
        );
        self::assertSame(
            '#/components/schemas/PlayerProfileParticipantDto',
            $schemas['PlayerProfileGameDto']['properties']['participants']['items']['$ref'] ?? null
        );
        self::assertSame(
            ['playerId', 'displayName', 'placement', 'isSelf'],
            array_keys($schemas['PlayerProfileParticipantDto']['properties'])
        );
    }

    public function testPublicProfileDocumentsSchemaAnd401And403And404(): void
    {
        $document = $this->document();

        $operation = $document['paths']['/api/player/{id}/profile']['get'];
        self::assertSame(['Player'], $operation['tags']);
        foreach (['200', '401', '403', '404'] as $status) {
            self::assertArrayHasKey($status, $operation['responses'], $status);
        }
        self::assertStringContainsString('PLAYER_NOT_FOUND', $operation['responses']['404']['description']);
        self::assertSame(
            '#/components/schemas/PlayerPublicProfileResponseDto',
            $operation['responses']['200']['content']['application/json']['schema']['$ref']
        );

        $properties = $document['components']['schemas']['PlayerPublicProfileResponseDto']['properties'];
        self::assertSame(['playerId', 'displayName', 'stats'], array_keys($properties));
        self::assertSame('#/components/schemas/PlayerProfileStatsDto', $properties['stats']['$ref']);
    }

    public function testStartGameRequestDocumentsOnlyCamelCaseSettingKeys(): void
    {
        $properties = array_keys($this->document()['components']['schemas']['StartGameRequest']['properties']);

        foreach (['startScore', 'doubleOut', 'tripleOut'] as $key) {
            self::assertContains($key, $properties);
        }
        foreach (['startscore', 'doubleout', 'tripleout'] as $legacyKey) {
            self::assertNotContains($legacyKey, $properties);
        }
    }

    public function testGameStartDocumentsNoConflictingSettingKeys(): void
    {
        $description = $this->document()['paths']['/api/game/{gameId}/start']['post']['responses']['400']['description'] ?? '';

        self::assertStringNotContainsString('REQUEST_CONFLICTING_SETTING_KEYS', $description);
        self::assertStringContainsString('REQUEST_INVALID_JSON_BODY', $description);
    }

    public function testRequestValidationFailedSchemaDocumentsUnknownField(): void
    {
        $schema = $this->document()['components']['schemas']['RequestValidationFailed'];

        self::assertStringContainsString('UNKNOWN_FIELD', $schema['properties']['violations']['items']['properties']['code']['description'] ?? '');
    }

    public function testGameStartDocumentsTheGameStateAsItsSuccessBody(): void
    {
        $responses = $this->document()['paths']['/api/game/{gameId}/start']['post']['responses'];

        self::assertSame('#/components/schemas/GameResponseDto', $responses['200']['content']['application/json']['schema']['$ref'] ?? null);
    }

    public function testRoomCreateAndRematchDocumentTheOpenLobbyReuse(): void
    {
        $paths = $this->document()['paths'];

        foreach (['/api/room/create', '/api/room/{id}/rematch'] as $path) {
            self::assertStringContainsString('höchstens ein Spiel in der Lobby', $paths[$path]['post']['description'] ?? '', $path);
        }
    }

    public function testRoomCreateDocuments404ForAnUnknownPlayer(): void
    {
        $responses = $this->document()['paths']['/api/room/create']['post']['responses'];

        self::assertStringContainsString('PLAYER_NOT_FOUND', $responses['404']['description'] ?? '');
    }

    public function testRoomCreateNoLongerDocumentsAFullRoomButKeepsTheConcurrentChange(): void
    {
        $conflict = $this->document()['paths']['/api/room/create']['post']['responses']['409']['description'] ?? '';

        self::assertStringNotContainsString('GAME_ROOM_FULL', $conflict);
        self::assertStringContainsString(ConcurrentChangeException::OPENAPI_DESCRIPTION, $conflict);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function boundedRequestLists(): iterable
    {
        yield 'playerIds' => ['RoomCreateRequest', 'playerIds'];
        yield 'excludePlayerIds' => ['RoomCreateRequest', 'excludePlayerIds'];
        yield 'positions' => ['UpdatePlayerOrderRequest', 'positions'];
    }

    #[DataProvider('boundedRequestLists')]
    public function testRequestSchemaShowsTheSeatLimitOnTheList(string $schema, string $field): void
    {
        $property = $this->document()['components']['schemas'][$schema]['properties'][$field];

        self::assertSame(10, $property['maxItems'] ?? null);
        self::assertArrayNotHasKey('minItems', $property);
    }

    public function testRoomCreateDocumentsTheGameIdAsANonNullableInteger(): void
    {
        $document = $this->document();
        $schema = $document['paths']['/api/room/create']['post']['responses']['200']['content']['application/json']['schema'];
        if ('' !== $schema['$ref']) {
            $schema = $document['components']['schemas'][substr($schema['$ref'], strlen('#/components/schemas/'))];
        }

        $gameId = $schema['properties']['gameId'];
        self::assertSame('integer', $gameId['type'] ?? null);
        self::assertFalse($gameId['nullable'] ?? false);
        self::assertSame(['success', 'gameId'], $schema['required'] ?? null);
    }

    public function testRoomCreateDocumentsPreviousGameIdAsDeprecated(): void
    {
        $previousGameId = $this->document()['components']['schemas']['RoomCreateRequest']['properties']['previousGameId'];

        self::assertTrue($previousGameId['deprecated'] ?? false);
        self::assertStringContainsString('ignoriert', $previousGameId['description'] ?? '');
    }

    /**
     * Asserts a property that is either the referenced schema or null.
     *
     * swagger-php 6.1.0 marks the property itself `nullable`; 6.20.1 moves the null into a
     * second `oneOf` branch that accepts only null. Both say the same in OpenAPI 3.0.
     *
     * @param array<string, mixed> $property
     */
    private function assertNullableReference(string $ref, array $property): void
    {
        $branches = $property['oneOf'] ?? null;
        self::assertIsArray($branches);
        self::assertIsArray($branches[0] ?? null);
        self::assertSame($ref, $branches[0]['$ref'] ?? null);
        if (true === ($property['nullable'] ?? null)) {
            self::assertCount(1, $branches);

            return;
        }

        self::assertCount(2, $branches);
        self::assertIsArray($branches[1] ?? null);
        self::assertTrue($branches[1]['nullable'] ?? null);
        self::assertSame([null], $branches[1]['enum'] ?? null);
    }

    /**
     * Follows $keys into nested arrays, failing when a level is missing or not an array.
     */
    private function valueAt(mixed $data, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($data);
            self::assertArrayHasKey($key, $data);
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * @return OpenApiDocument
     */
    private function document(): array
    {
        if (null === $this->document) {
            $client = self::createClient(['environment' => 'dev', 'debug' => true]);
            $client->request('GET', '/api/doc.json');
            self::assertResponseStatusCodeSame(Response::HTTP_OK);
            /** @var OpenApiDocument $decoded */
            $decoded = json_decode((string) $client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $this->document = $decoded;
        }

        return $this->document;
    }

    /**
     * @return list<array{string, string, OpenApiOperation}>
     */
    private function operations(): array
    {
        $operations = [];
        foreach ($this->document()['paths'] as $path => $item) {
            foreach ($item as $method => $operation) {
                if ([] !== $operation['responses']) {
                    $operations[] = [$path, $method, $operation];
                }
            }
        }

        return $operations;
    }

    /**
     * @return array{name: string, methods: list<string>, controller: string}|null
     */
    private function routeFor(string $path, string $method): ?array
    {
        $router = self::getContainer()->get('router');
        self::assertNotEmpty($router->getRouteCollection()->all());

        foreach ($router->getRouteCollection() as $name => $route) {
            if (ltrim($route->getPath(), '/') !== ltrim($path, '/')) {
                continue;
            }
            $methods = array_values(array_map(strtolower(...), $route->getMethods()));
            $controller = $route->getDefault('_controller');
            if ([] === $methods || in_array(strtolower($method), $methods, true)) {
                return ['name' => $name, 'methods' => $methods, 'controller' => is_string($controller) ? $controller : ''];
            }
        }

        return null;
    }

    /**
     * Returns the status a #[MapRequestPayload] argument fails validation with, or null
     * when the action binds no request payload.
     */
    private function payloadValidationStatus(string $controller): ?int
    {
        if (!str_contains($controller, '::')) {
            return null;
        }

        [$class, $action] = explode('::', $controller, 2);
        foreach (new ReflectionMethod($class, $action)->getParameters() as $parameter) {
            foreach ($parameter->getAttributes(MapRequestPayload::class) as $attribute) {
                return $attribute->newInstance()->validationFailedStatusCode;
            }
        }

        return null;
    }

    private function bindsQueryParameter(string $controller): bool
    {
        if (!str_contains($controller, '::')) {
            return false;
        }

        [$class, $action] = explode('::', $controller, 2);

        return array_any(new ReflectionMethod($class, $action)->getParameters(), fn (ReflectionParameter $parameter): bool => [] !== $parameter->getAttributes(MapQueryParameter::class));
    }
}
