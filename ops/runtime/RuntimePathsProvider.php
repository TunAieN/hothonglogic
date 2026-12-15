<?php
namespace VtoRuntime;
/** Profile-local public root; payload storage and private sessions remain distinct. */
final class RuntimePathsProvider extends \Illuminate\Support\ServiceProvider
{
    public function register(): void
    {
        $path = config('runtime_paths.public');
        if (! is_string($path) || $path === '') throw new \RuntimeException('Runtime public root missing');
        $this->app->usePublicPath($path);
    }
}
