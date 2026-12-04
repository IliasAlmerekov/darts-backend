<?php

declare(strict_types=1);

namespace App\Controller;

use App\Dto\ClientLogEntryRequest;
use App\Service\ClientLog\ClientLogServiceInterface;
use JsonException;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Exception\ExceptionInterface as SerializerException;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Accepts warn and error log entries from the frontend (#346).
 *
 * navigator.sendBeacon posts the JSON as a text/plain Blob, so the body is read raw instead of
 * through #[MapRequestPayload], which answers 415 to text/plain and 422 to invalid input. The
 * client never reads the response: every request that reaches this action answers 204, and an
 * entry that is rate-limited, too large, malformed or invalid is dropped without a line on the
 * `client` channel; unparsable JSON leaves only a debug line on the default channel.
 * CrossOriginRequestSubscriber has already answered 403 to a foreign-origin request.
 */
#[OA\Tag(name: 'Logging')]
final class ClientLogController extends AbstractController
{
    /** Largest body in bytes that is still read; a larger one is dropped. */
    public const int MAX_BODY_BYTES = 16384;

    /** Requests per client IP and minute; framework.yaml reads it for the `client_log` limiter. */
    public const int RATE_LIMIT_PER_MINUTE = 30;

    public function __construct(
        private readonly RateLimiterFactoryInterface $clientLogLimiter,
        private readonly DenormalizerInterface $denormalizer,
        private readonly ValidatorInterface $validator,
        private readonly ClientLogServiceInterface $clientLogs,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Logs one client entry on the `client` channel and answers 204, whatever happened to it.
     */
    #[OA\RequestBody(
        description: 'Ein Log-Eintrag als JSON. `navigator.sendBeacon` sendet ihn als `text/plain`; beide Content-Types werden gleich gelesen. Ein Body über '.(self::MAX_BODY_BYTES / 1024).' KB, ungültiges JSON oder ein fehlendes Pflichtfeld verwirft den Eintrag, die Antwort bleibt 204.',
        required: true,
        content: [
            new OA\MediaType(mediaType: 'application/json', schema: new OA\Schema(ref: new Model(type: ClientLogEntryRequest::class))),
            new OA\MediaType(mediaType: 'text/plain', schema: new OA\Schema(ref: new Model(type: ClientLogEntryRequest::class))),
        ],
    )]
    #[OA\Response(
        response: Response::HTTP_NO_CONTENT,
        description: 'Immer ohne Body, auch wenn der Eintrag verworfen wurde: über '.self::RATE_LIMIT_PER_MINUTE.' Requests pro Minute und IP, Body über '.(self::MAX_BODY_BYTES / 1024).' KB, ungültiges JSON, ungültiger Eintrag, oder weder `Origin` noch `Sec-Fetch-Site` gesetzt. Ein Request anderer Herkunft antwortet wie jeder schreibende `/api`-Request mit 403 `CROSS_ORIGIN_REQUEST` und wird nicht geloggt.',
    )]
    #[Security(name: null)]
    #[Route('/api/client-logs', name: 'api_client_logs', methods: ['POST'], format: 'json')]
    public function create(Request $request): Response
    {
        $entry = $this->acceptedEntry($request);
        if ($entry instanceof ClientLogEntryRequest) {
            $this->clientLogs->record($entry, $request->getClientIp());
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * The request counts against the per-IP limit before anything else is checked. The limit
     * and the header check live here, not in a subscriber like RegistrationRateLimitSubscriber,
     * because a dropped entry must still answer 204 and not an error response.
     * CrossOriginRequestSubscriber lets a request with neither `Sec-Fetch-Site` nor `Origin`
     * through; browsers send one of them, so such a request is not the app's and is dropped.
     */
    private function acceptedEntry(Request $request): ?ClientLogEntryRequest
    {
        if (!$this->clientLogLimiter->create($request->getClientIp() ?? 'unknown')->consume()->isAccepted()) {
            return null;
        }
        if (!$request->headers->has('Sec-Fetch-Site') && !$request->headers->has('Origin')) {
            return null;
        }
        $body = $request->getContent();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return null;
        }

        return $this->entryFrom($body);
    }

    private function entryFrom(string $body): ?ClientLogEntryRequest
    {
        try {
            // A JSON scalar or null fails the denormalizer like a wrongly typed field does.
            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            if ($this->hasErrorList($data)) {
                return null;
            }
            // A newer frontend may send fields this backend does not know yet; its entry still counts.
            $entry = $this->denormalizer->denormalize($data, ClientLogEntryRequest::class, null, [AbstractNormalizer::ALLOW_EXTRA_ATTRIBUTES => true]);
        } catch (JsonException|SerializerException $exception) {
            // A malformed entry is dropped and still answers 204 (#346). Debug level only: prod
            // writes it only when the same request also logs an error, so an anonymous client
            // cannot fill stderr with parse failures. Only the class, as the message may quote the body.
            $this->logger->debug('Dropped a malformed client log entry.', ['exception' => $exception::class]);

            return null;
        }

        return 0 === count($this->validator->validate($entry)) ? $entry : null;
    }

    /**
     * The denormalizer turns a JSON list into an empty ClientLogErrorRequest, so `"error": [1, 2]`
     * would pass validation. `{}` decodes to the same empty array as `[]`, so an empty list stays
     * accepted as an empty error object.
     */
    private function hasErrorList(mixed $data): bool
    {
        $error = is_array($data) ? ($data['error'] ?? null) : null;

        return is_array($error) && [] !== $error && array_is_list($error);
    }
}
