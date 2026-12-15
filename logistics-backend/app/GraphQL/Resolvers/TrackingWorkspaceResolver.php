<?php

namespace App\GraphQL\Resolvers;

use App\Services\Orders\TrackingWorkspace;

final class TrackingWorkspaceResolver
{
    public function options(): array { return app(TrackingWorkspace::class)->options(); }
    public function listing($_, array $args): array { return app(TrackingWorkspace::class)->listing($args); }
    public function detail($_, array $args): array { return app(TrackingWorkspace::class)->detail($args); }

    public function replaceConsignment($_, array $args): bool
    {
        try {
            app(\App\Services\Orders\ConsignmentTracking::class)->replaceByStaff(
                (int) $args['order_id'], $args['input'], (int) auth()->id()
            );
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            if (! in_array($exception->getStatusCode(), [409, 422], true)) throw $exception;
            throw new \App\Exceptions\StaffOrderException(
                $exception->getMessage(), $exception->getStatusCode(), 'CONSIGNMENT_TRACKING_UPDATE_BLOCKED',
            );
        }
        return true;
    }
}
