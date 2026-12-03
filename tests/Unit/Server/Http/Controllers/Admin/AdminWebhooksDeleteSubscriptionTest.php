<?php

/**
 * Phlix media server test: Admin controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use PHPUnit\Framework\TestCase;
use Phlix\Server\Http\Controllers\Admin\AdminWebhooksController;
use Phlix\Server\Http\Request;
use Phlix\Webhooks\WebhookService;

/**
 * S-server-plugins-10 (finding phlix-server-plugins-032): deleting a webhook
 * subscription that does not exist used to answer 204 unconditionally — the
 * service returned true on a zero-row DELETE, so the admin saw success for a
 * miss. Now the service carries write truth and the controller answers 404
 * when nothing was deleted. (The 500-envelope law for this controller lives
 * in ExceptionMessageContainmentTest; the 404 arm deliberately carries its
 * own fixed copy, not the generic 500 constant.)
 */
final class AdminWebhooksDeleteSubscriptionTest extends TestCase
{
    public function testDeletingAnExistingSubscriptionStillAnswersEmptyNoContent(): void
    {
        $service = $this->createMock(WebhookService::class);
        $service->expects($this->once())
            ->method('deleteSubscription')
            ->with(42)
            ->willReturn(true);

        $controller = new AdminWebhooksController($service);
        $request = $this->createMock(Request::class);

        $response = $controller->deleteSubscription($request, ['id' => '42']);

        $this->assertSame(204, $response->statusCode);
    }

    public function testDeletingAMissingSubscriptionAnswersNotFoundNotTheaterNoContent(): void
    {
        $service = $this->createMock(WebhookService::class);
        $service->expects($this->once())
            ->method('deleteSubscription')
            ->with(999)
            ->willReturn(false);

        $controller = new AdminWebhooksController($service);
        $request = $this->createMock(Request::class);

        $response = $controller->deleteSubscription($request, ['id' => '999']);

        $this->assertSame(404, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->body, true);
        $this->assertFalse($body['success']);
        $this->assertSame('Not found', $body['error']);
        $this->assertSame('Webhook subscription not found.', $body['message']);
    }

    public function testInvalidIdStillAnswersValidationErrorNotFourOhFour(): void
    {
        $service = $this->createMock(WebhookService::class);
        $service->expects($this->never())->method('deleteSubscription');

        $controller = new AdminWebhooksController($service);
        $request = $this->createMock(Request::class);

        $response = $controller->deleteSubscription($request, ['id' => 'not-a-number']);

        $this->assertSame(400, $response->statusCode);
    }
}
