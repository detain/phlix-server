<?php

/**
 * Phlix media server component: Webhooks.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers\Admin;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Webhooks\WebhookDispatcher;
use Phlix\Webhooks\WebhookEventCatalog;
use Phlix\Webhooks\WebhookService;
use InvalidArgumentException;
use Throwable;

/**
 * Admin API controller for webhook subscription and delivery management.
 *
 * Endpoints:
 * - GET    /api/v1/admin/webhooks/subscriptions       — list all subscriptions
 * - POST   /api/v1/admin/webhooks/subscriptions       — create subscription
 * - DELETE /api/v1/admin/webhooks/subscriptions/{id}  — delete subscription
 * - GET    /api/v1/admin/webhooks/deliveries           — get deliveries (filter by event_id)
 *
 * ## Deliveries created here are V2-SIGNED (135, findings -033/-035)
 *
 * This is the CANONICAL webhook subsystem: it receives production domain
 * events (`user.login`, `playback.*`, `library.updated`, … via
 * {@see WebhookEventSubscriber}) and, since migration 135, every
 * subscription row carries a `secret`. {@see WebhookService} stamps each
 * delivery with `X-Phlix-Signature-V2` over the exact raw body bytes using
 * that subscription's secret — and REFUSES a delivery whose secret is
 * missing rather than sending it unsigned. The create response below reveals
 * the minted secret EXACTLY ONCE (rotation is re-create); read/list
 * endpoints never carry it. The legacy signed-registry surface
 * (`/api/v1/admin/webhooks`, {@see WebhookDispatcher}) is separate and
 * unchanged.
 */
final class AdminWebhooksController
{
    /**
     * SH-003 (M-SERVER-05 idiom): the operator-facing `message` carried by every
     * 500 envelope this class emits ({@see errorResponse()}). Service failures
     * reach the wire through that helper as raw exception text — including
     * re-thrown `PDOException` statements — so they are logged server-side
     * ({@see logFailure()}) and the wire carries this constant. Envelope SHAPE
     * unchanged, no wire error codes added — contract law.
     */
    // Concatenated to keep the PSR-12 warning-strict src gate happy; the
    // runtime value is one flat string (pinned verbatim by the law test).
    private const GENERIC_FAILURE_MESSAGE = 'An internal error occurred while handling the '
        . 'webhook request. The details were logged server-side.';

    /**
     * @param WebhookService $webhookService Webhook service for operations
     */
    public function __construct(
        private readonly WebhookService $webhookService,
    ) {
    }

    /**
     * List all webhook subscriptions.
     *
     * GET /api/v1/admin/webhooks/subscriptions
     *
     * @param Request              $request HTTP request
     * @param array<string, string> $params Path parameters (unused)
     *
     * @return Response JSON response with subscriptions list
     */
    public function listSubscriptions(Request $request, array $params): Response
    {
        try {
            $subscriptions = $this->webhookService->listSubscriptions();

            return (new Response())->json([
                'success' => true,
                'data' => [
                    'subscriptions' => array_map(
                        fn($sub) => $sub->toArray(),
                        $subscriptions
                    ),
                    'total' => count($subscriptions),
                ],
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse('Failed to list subscriptions', $e);
        }
    }

    /**
     * Create a new webhook subscription.
     *
     * POST /api/v1/admin/webhooks/subscriptions
     * Body: { "url": string, "events": string[], "secret"?: string }
     *
     * The signing secret (migration 135 column) is minted here when the
     * caller omits one — `bin2hex(random_bytes(32))` — and the concrete
     * value is handed to the service so the create response can reveal it
     * EXACTLY ONCE. It never appears on any read/list wire afterwards
     * (WebhookSubscriptionRecord::toArray() omits it by law); rotate by
     * re-creating the subscription. An explicit `secret` is accepted for
     * operators pre-sharing a receiver-side secret: non-empty, at most 255
     * chars (the column width), rejected with the standard 400 envelope
     * otherwise.
     *
     * @param Request              $request HTTP request
     * @param array<string, string> $params Path parameters (unused)
     *
     * @return Response JSON response with created subscription (plus the
     *                  one-time secret) or error
     */
    public function createSubscription(Request $request, array $params): Response
    {
        try {
            $body = $request->body;

            $url = $this->validateUrl($body['url'] ?? null);
            if ($url === null) {
                return $this->validationError('Invalid or missing "url" field');
            }

            $events = $this->validateEvents($body['events'] ?? null);
            if ($events === null) {
                return $this->validationError(
                    'Invalid or missing "events" field. Must be an array of valid event types.'
                );
            }

            $rawSecret = $body['secret'] ?? null;
            if ($rawSecret !== null && (!is_string($rawSecret) || $rawSecret === '' || strlen($rawSecret) > 255)) {
                return $this->validationError(
                    'Invalid "secret" field. Must be a non-empty string of at most 255 characters.'
                );
            }
            $secret = $rawSecret ?? bin2hex(random_bytes(32));

            $subscriptionId = $this->webhookService->createSubscription($url, $events, $secret);

            $subscriptions = $this->webhookService->listSubscriptions();
            $created = null;
            foreach ($subscriptions as $sub) {
                if ($sub->id === $subscriptionId) {
                    $created = $sub;
                    break;
                }
            }

            return (new Response())->status(201)->json([
                'success' => true,
                'data' => [
                    'subscription' => $created?->toArray(),
                    'secret' => $secret,
                ],
            ]);
        } catch (InvalidArgumentException $e) {
            return $this->validationError($e->getMessage());
        } catch (Throwable $e) {
            return $this->errorResponse('Failed to create subscription', $e);
        }
    }

    /**
     * Delete a webhook subscription.
     *
     * DELETE /api/v1/admin/webhooks/subscriptions/{id}
     *
     * @param Request              $request HTTP request
     * @param array<string, string> $params Path parameters including 'id'
     *
     * @return Response Empty 204 on success, 404 when no row matched, or error
     *                  response
     */
    public function deleteSubscription(Request $request, array $params): Response
    {
        try {
            $id = $this->validateId($params['id'] ?? null);
            if ($id === null) {
                return $this->validationError('Invalid or missing subscription ID');
            }

            $deleted = $this->webhookService->deleteSubscription($id);
            if (!$deleted) {
                // S-server-plugins-10 (finding phlix-server-plugins-032): the
                // delete carries write truth now — a miss-id delete affected no
                // row, so the wire says 404 instead of a theater 204.
                return (new Response())->status(404)->json([
                    'success' => false,
                    'error' => 'Not found',
                    'message' => 'Webhook subscription not found.',
                ]);
            }

            return (new Response())->status(204);
        } catch (Throwable $e) {
            return $this->errorResponse('Failed to delete subscription', $e);
        }
    }

    /**
     * Get webhook deliveries, optionally filtered by event ID.
     *
     * GET /api/v1/admin/webhooks/deliveries?event_id=X
     *
     * @param Request              $request HTTP request
     * @param array<string, string> $params Path parameters (unused)
     *
     * @return Response JSON response with deliveries list
     */
    public function getDeliveries(Request $request, array $params): Response
    {
        try {
            $eventId = $this->validateOptionalId($request->query['event_id'] ?? null);

            if ($eventId !== null) {
                $deliveries = $this->webhookService->getDeliveriesForEvent($eventId);
            } else {
                // If no event_id provided, return pending retries
                $deliveries = $this->webhookService->getPendingRetries();
            }

            return (new Response())->json([
                'success' => true,
                'data' => [
                    'deliveries' => array_map(
                        fn($delivery) => $delivery->toArray(),
                        $deliveries
                    ),
                    'total' => count($deliveries),
                ],
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse('Failed to get deliveries', $e);
        }
    }

    /**
     * Validate and return a valid URL or null.
     *
     * @param mixed $url Raw URL value
     *
     * @return string|null Valid URL or null if invalid
     */
    private function validateUrl(mixed $url): ?string
    {
        if (!is_string($url) || $url === '') {
            return null;
        }

        $url = trim($url);
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        // SSRF guard: reject loopback/link-local/private/metadata targets
        try {
            SsrfGuard::assertPublicUrl($url);
        } catch (InvalidArgumentException) {
            return null;
        }

        return $url;
    }

    /**
     * Validate and return an array of valid event types or null.
     *
     * @param mixed $events Raw events value
     *
     * @return array<string>|null Array of valid event types or null if invalid
     */
    /**
     * Gate the requested event list against the canonical
     * {@see WebhookEventCatalog} — exactly what the live emitter
     * ({@see \Phlix\Webhooks\WebhookEventSubscriber}) produces and the admin
     * SPA picker offers. The pre-R5-03 list here (media-dot scanned/transcode
     * dots/user-dot watched/syncplay dots) named events nothing ever emitted,
     * so subscriptions created through this API could never match a delivery.
     * Legacy emitter names (media-dot started, played, stopped and added) are
     * still accepted at this boundary and stored normalized to their
     * canonical successors.
     *
     * @param mixed $events Requested event type list
     *
     * @return list<string>|null Canonical event names, or null on rejection
     */
    private function validateEvents(mixed $events): ?array
    {
        if (!is_array($events) || $events === []) {
            return null;
        }

        $validEvents = [];
        foreach ($events as $event) {
            if (!is_string($event)) {
                return null;
            }
            // Parse, don't validate: legacy aliases are accepted here and
            // stored in canonical form, so webhook_subscriptions rows only
            // ever contain catalogue names.
            if (!WebhookEventCatalog::isAccepted($event)) {
                return null;
            }
            $validEvents[] = WebhookEventCatalog::normalize($event);
        }

        return $validEvents;
    }

    /**
     * Validate and return a positive integer ID or null.
     *
     * @param mixed $id Raw ID value
     *
     * @return int|null Positive integer ID or null if invalid
     */
    private function validateId(mixed $id): ?int
    {
        if (!is_string($id) && !is_int($id)) {
            return null;
        }

        $intId = is_int($id) ? $id : (int) $id;
        if ($intId <= 0) {
            return null;
        }

        return $intId;
    }

    /**
     * Validate and return a positive integer ID or null (for optional fields).
     *
     * @param mixed $id Raw ID value
     *
     * @return int|null Positive integer ID, null for empty/missing, or null if invalid non-empty
     */
    private function validateOptionalId(mixed $id): ?int
    {
        if ($id === null || $id === '') {
            return null;
        }

        return $this->validateId($id);
    }

    /**
     * Create a validation error response.
     *
     * @param string $message Error message
     *
     * @return Response 400 error response
     */
    private function validationError(string $message): Response
    {
        return (new Response())->status(400)->json([
            'success' => false,
            'error' => 'Validation failed',
            'message' => $message,
        ]);
    }

    /**
     * Create the 500 error response. SH-003: the raw message is logged, the
     * wire carries {@see GENERIC_FAILURE_MESSAGE}.
     *
     * @param string    $context Per-arm error label (unchanged wire copy).
     * @param Throwable $e       The caught failure.
     *
     * @return Response 500 error response
     */
    private function errorResponse(string $context, Throwable $e): Response
    {
        self::logFailure($context, $e);

        return (new Response())->status(500)->json([
            'success' => false,
            'error' => $context,
            'message' => self::GENERIC_FAILURE_MESSAGE,
        ]);
    }

    /**
     * SH-003: full exception detail goes to the HTTP log channel, never to the
     * wire. Mirrors AdminSettingsController::logFailure() (M-SERVER-05).
     *
     * @param string    $event Log event label (the per-arm copy).
     * @param Throwable $e     The caught failure.
     */
    private static function logFailure(string $event, Throwable $e): void
    {
        LoggerFactory::get(LogChannels::HTTP)->error($event, [
            'exception' => $e::class,
            'message'   => $e->getMessage(),
            'file'      => $e->getFile(),
            'line'      => $e->getLine(),
        ]);
    }
}
