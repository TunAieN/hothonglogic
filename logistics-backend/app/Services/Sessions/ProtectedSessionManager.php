<?php

namespace App\Services\Sessions;

use App\Services\Redis\VerifiedConnection;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\SessionManager;

final class ProtectedSessionManager extends SessionManager
{
    public function getDefaultDriver()
    {
        if (parent::getDefaultDriver() !== 'file') {
            throw new SessionProtectionUnavailable('session_protection_requires_file');
        }

        return 'file';
    }

    protected function createNativeDriver()
    {
        return $this->buildSession(new RevocationFileHandler(
            new FileSessionHandler($this->container->make('files'), $this->config->get('session.files'), $this->config->get('session.lifetime')),
            new VerifiedConnection((array) $this->config->get('security_redis.sessions'), true),
            (int) $this->config->get('session.lifetime') * 60,
        ));
    }
}
