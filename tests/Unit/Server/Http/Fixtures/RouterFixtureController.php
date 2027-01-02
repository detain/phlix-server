<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Fixtures;

use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;

/**
 * A tiny, real controller used to exercise the Router's string-handler
 * resolution path (SV-4.8): the DI-container branch, resolved via
 * `$container->get(self::class)`. Having a concrete, autoloadable class name is
 * required because that branch passes the FQCN string to the container.
 *
 * It used to serve the container-less fallback branch (`new self()`) too. That
 * branch is deleted by S-http-037 (finding phlix-server-http-049) — a string
 * handler on a container-less router now throws rather than being built bare —
 * and the throw is pinned by `RouterTest`'s `BareConstructionProbe`, which
 * counts its own constructions because "no instance was created" is the
 * property there.
 */
final class RouterFixtureController
{
    /** @var bool Flipped to true once handle()/returnsNonResponse() runs, proving the method was invoked. */
    public bool $handled = false;

    /**
     * Normal handler: records invocation and returns a marked Response so a
     * test can assert this instance's method actually ran.
     *
     * @param array<string, string> $params
     */
    public function handle(Request $request, array $params): Response
    {
        $this->handled = true;

        return (new Response())
            ->status(200)
            ->json(['from' => 'RouterFixtureController', 'params' => $params]);
    }

    /**
     * Handler that deliberately returns a non-Response value to exercise the
     * BadMethodCallException guard in Router::callHandler() for the array/DI path.
     *
     * @param array<string, string> $params
     * @return array<string, string>
     */
    public function returnsNonResponse(Request $request, array $params): array
    {
        $this->handled = true;

        return ['not' => 'a response'];
    }
}
