<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use PDOException;
use Symfony\Component\HttpFoundation\Response;

class DemoAutoAuthMiddleware
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check()) {
            return $next($request);
        }

        if (! app()->environment('local', 'testing') && ! (bool) config('demo.auto_auth_enabled', false)) {
            return $next($request);
        }

        $email = config('demo.auto_auth_email', 'demo@anagnosis.test');

        if (! is_string($email) || $email === '') {
            return $next($request);
        }

        try {
            if (! Schema::hasTable('users')) {
                return $next($request);
            }

            $user = User::query()->where('email', $email)->first();

            if ($user instanceof User) {
                Auth::login($user);
            }
        } catch (QueryException|PDOException) {
            // Allow boot/rendering before the demo SQLite database is created or migrated.
        }

        return $next($request);
    }
}
