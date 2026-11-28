<?php

declare(strict_types=1);

namespace Fluxx\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sends the back office URLs of Fluxx before 1.25 (/fluxx/workflow/{code}/run/{id}…) to their address
 * under the Switchyard suite (/switchyard/fluxx/workflows/{code}/runs/{id}…), query string included.
 */
final class LegacyRedirectController extends AbstractController
{
    public function __invoke(Request $request, string $path = ''): RedirectResponse
    {
        $path = '' === $path ? '' : '/'.$path;
        $path = (string) preg_replace('#^/workflow(?=/|$)#', '/workflows', $path);
        $path = str_replace(['/run/', '/step/'], ['/runs/', '/steps/'], $path);
        $query = $request->getQueryString();
        $target = rtrim($this->generateUrl('fluxx_home'), '/').$path;

        return new RedirectResponse(null === $query ? $target : $target.'?'.$query, RedirectResponse::HTTP_MOVED_PERMANENTLY);
    }
}
