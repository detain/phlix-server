<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Auth\UserRepository;
use Phlix\Common\Http\UploadErrorMessages;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Storage\AvatarStorage;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;

/**
 * Avatar upload/delete endpoints for the authenticated user (Step 12.3).
 *
 * Each handler requires an authenticated user ($request->userId, set by the
 * entry point from the Bearer token / session cookie before dispatch and
 * enforced by AuthMiddleware on the route group).
 *
 * Handlers are referenced from {@see \Phlix\Server\WebPortal\WebPortalRouter}.
 * The Workerman HTTP daemon is the sole HTTP entry point (`start.php`; its
 * {@see \Phlix\Server\Workerman\HttpHandler} dispatches the `/api/*` surface
 * to that router), so a single registration serves every request — the old
 * FPM surface (`public/index.php`) was removed by S171 and is no longer an
 * auditor's defense target.
 */
class UserAvatarController
{
    public function __construct(
        private AvatarStorage $avatarStorage,
        private UserRepository $userRepository,
    ) {
    }

    /**
     * Upload a new avatar for the authenticated user.
     *
     * POST /api/v1/users/me/avatar
     * Content-Type: multipart/form-data
     *
     * Expects $_FILES['avatar'] or $_FILES['file'] to contain the uploaded image.
     *
     * Flow:
     * 1. Extract userId from $request->userId
     * 2. Check $request->files for uploaded file (key 'avatar' or 'file')
     * 3. Validate file was uploaded successfully (error_check in $_FILES)
     * 4. Call $this->avatarStorage->store($userId, $tmpPath)
     * 5. Call $this->userRepository->updateAvatar($userId, $avatarPath)
     * 6. Return { avatar_url: $this->avatarStorage->url($userId, $avatarPath) }
     *
     * @param Request              $request The HTTP request (userId set from auth)
     * @param array<string,string> $params  Route parameters (unused)
     *
     * @return Response JSON response with avatar_url or error
     *
     * @api_endpoint POST /api/v1/users/me/avatar
     *
     * @requires Authentication
     */
    public function uploadAvatar(Request $request, array $params): Response
    {
        $userId = $request->userId ?? '';
        if ($userId === '') {
            return (new Response())->status(401)->json(['error' => ControllerCopy::UNAUTHENTICATED_LABEL]);
        }

        $files = $request->files;
        $file = $files['avatar'] ?? $files['file'] ?? null;

        if ($file === null) {
            return (new Response())->status(400)->json(['error' => 'No file uploaded']);
        }

        // Validate upload success - $_FILES[$field]['error'] === UPLOAD_ERR_OK
        $error = is_array($file) && isset($file['error']) && is_int($file['error'])
            ? $file['error']
            : UPLOAD_ERR_NO_FILE;
        if ($error !== UPLOAD_ERR_OK) {
            return (new Response())->status(400)->json([
                'error' => 'Upload error: ' . UploadErrorMessages::describe($error),
            ]);
        }

        $tmpPath = is_array($file) && isset($file['tmp_name']) ? $file['tmp_name'] : '';
        if ($tmpPath === '' || !is_string($tmpPath)) {
            return (new Response())->status(400)->json(['error' => 'Invalid file data']);
        }

        try {
            $avatarPath = $this->avatarStorage->store($userId, $tmpPath);
        } catch (\InvalidArgumentException $e) {
            // S-server-http-15 (phlix-server-http-019): the validation copies
            // (MIME/empty/dimension/size — see AvatarStorage::validateTmpFile)
            // no longer ride the wire via getMessage(); the rejected upload's
            // actual reason is logged server-side (house R20-05 posture, as the
            // RuntimeException arm below already does) and the client gets the
            // fixed label + the registry-declared invalid_request token.
            LoggerFactory::get(LogChannels::HTTP)->error(
                'avatar upload rejected by validation',
                ['exception' => $e::class, 'message' => $e->getMessage()]
            );

            return (new Response())->error(
                400,
                'invalid_request',
                'Avatar upload rejected: the submitted file was not a valid image.'
            );
        } catch (\RuntimeException $e) {
            // R20-05: generic client copy (house voice, cf. AuthController's
            // "temporarily unavailable" lines); the exception itself — message
            // plus throw site — goes to the HTTP channel log, never to the wire.
            LoggerFactory::get(LogChannels::HTTP)->error('avatar storage error', ['exception' => $e]);
            return (new Response())->status(500)->json(['error' => 'Storage error, please try again later']);
        }

        $this->userRepository->updateAvatar($userId, $avatarPath);

        $avatarUrl = $this->avatarStorage->url($userId, $avatarPath);

        return (new Response())->json(['avatar_url' => $avatarUrl]);
    }

    /**
     * Delete the avatar for the authenticated user.
     *
     * DELETE /api/v1/users/me/avatar
     *
     * Flow:
     * 1. Extract userId from $request->userId
     * 2. Call $this->avatarStorage->delete($userId)
     * 3. Call $this->userRepository->clearAvatar($userId)
     * 4. Return { message: 'Avatar removed' }
     *
     * @param Request              $request The HTTP request (userId set from auth)
     * @param array<string,string> $params  Route parameters (unused)
     *
     * @return Response JSON response with success message or error
     *
     * @api_endpoint DELETE /api/v1/users/me/avatar
     *
     * @requires Authentication
     */
    public function deleteAvatar(Request $request, array $params): Response
    {
        $userId = $request->userId ?? '';
        if ($userId === '') {
            return (new Response())->status(401)->json(['error' => ControllerCopy::UNAUTHENTICATED_LABEL]);
        }

        $this->avatarStorage->delete($userId);
        $this->userRepository->clearAvatar($userId);

        return (new Response())->json(['message' => 'Avatar removed.']);
    }
}
