<?php

declare(strict_types=1);

namespace MaikSchneider\TcaApiTestPreview;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TYPO3\CMS\Core\Context\Context;
use TYPO3\CMS\Core\Context\VisibilityAspect;

/**
 * Sets the visibility aspect before the API middleware, as the admin panel's preview
 * module does for a backend user with "show hidden records": X-Test-Show-Hidden: 1.
 */
final readonly class SimulateAdminPanelVisibility implements MiddlewareInterface
{
    public function __construct(private Context $context)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->getHeaderLine('X-Test-Show-Hidden') === '1') {
            $this->context->setAspect('visibility', new VisibilityAspect(true, true, false, true));
        }

        return $handler->handle($request);
    }
}
