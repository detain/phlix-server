<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use Phlix\Auth\PasswordChangeRequiredException;
use PHPUnit\Framework\TestCase;

/**
 * Review server__copywriter M-SERVER-03: the forced-password-change 403 told
 * members to "Please use the password reset link" — a reset link does not
 * exist in this product. At review time the only reset surface was admin-side
 * (POST /admin/users/{id}/reset-password) and the member-side completion flow
 * was explicitly not shipped (the AuthManager login-path comment said so
 * outright at the time). A member hitting this wall was pointed at phantom UI.
 *
 * The shipped copy directs the member to their administrator. The stable
 * code (auth.password_change_required) is wire contract and stays pinned
 * here.
 *
 * S-server-once-33 era note: the member-side completion flow is now
 * shipped — an admin reset EMAILS the single-use token and it is redeemed
 * at POST /api/v1/auth/reset-password (the hold and the token clear in one
 * atomic write; the CLI stays the operator escape hatch). The message copy
 * is UNCHANGED: an account latched by an admin still needs that admin to
 * start the reset, so 'ask your server administrator to reset it' remains
 * the correct first instruction, and no version of this copy may promise a
 * self-serve reset LINK (there is no form; the redeem rail is an API
 * endpoint the emailed token drives).
 *
 * @package Phlix\Tests\Unit\Auth
 */
final class PasswordChangeRequiredCopyTest extends TestCase
{
    public static function testMessageNeverPromisesAPhantomResetLink(): void
    {
        $message = (new PasswordChangeRequiredException())->getMessage();

        self::assertStringNotContainsString(
            'reset link',
            $message,
            'the forced-change message must not point at a password-reset link the server does not have.'
        );
    }

    public static function testMessageNamesTheOnlyActorWhoCanUnblock(): void
    {
        $message = (new PasswordChangeRequiredException())->getMessage();

        self::assertSame(
            'Your password must be changed before you can sign in. Ask your server administrator to reset it.',
            $message,
            'the shipped member-facing sentence (review server__copywriter M-SERVER-03 cure).'
        );
    }

    public static function testStableErrorCodeIsUnchanged(): void
    {
        self::assertSame(
            'auth.password_change_required',
            (new PasswordChangeRequiredException())->errorCode,
            'the dotted wire code is contract; only the human copy may move.'
        );
    }
}
