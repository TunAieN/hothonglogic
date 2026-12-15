<?php

namespace App\Http\Middleware;

use App\Services\Sessions\RevocationFileHandler;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

/** Rotate rejected cookie IDs into an empty anonymous session, never adopt their payload. */
final class ProtectedStartSession extends StartSession
{
    protected function startSession(Request $request, $session)
    {
        $session = parent::startSession($request, $session);
        $handler = $session->getHandler();
        if ($handler instanceof RevocationFileHandler && $handler->needsAnonymousRotation()) {
            $session->invalidate();
            $session->regenerateToken();
            $handler->afterAnonymousReset($session->getId(), $session->all());
        }

        return $session;
    }
}
