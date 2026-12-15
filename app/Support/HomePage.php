<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Page d'arrivée d'un utilisateur : la première du menu à laquelle il a droit.
 * Les droits sont lus sur les routes (middlewares permission / role), pour n'être écrits qu'à un endroit.
 */
class HomePage
{
    /** Pages candidates, dans l'ordre du menu. */
    private const PAGES = [
        'dashboard.manager', 'dashboard.show', 'dashboard.index',
        'transactions.index', 'customers.index', 'organizations.index', 'transactions.summary',
        'finance.bank-balances', 'bill-payments.index',
        'customer360.dashboard', 'network.dashboard',
        'operations.index', 'operations.verification', 'qrcode.index',
        'draws.index', 'daily-report.index',
        'pca.index', 'aml.alerts', 'fraudes.index', 'kyc.index', 'ancien_cdrapp',
        'admin.users.index', 'admin.employees.index', 'admin.agencies.index', 'admin.roles.index',
        'admin.audit-logs.index', 'admin.exports.index', 'reports.revenue-email',
    ];

    public static function url(User $user): string
    {
        foreach (self::PAGES as $name) {
            $route = Route::getRoutes()->getByName($name);

            if ($route && self::allows($user, $route)) {
                return route($name, absolute: false);
            }
        }

        // Aucun droit : le profil est ouvert à tout utilisateur connecté
        return route('profile.index', absolute: false);
    }

    /** Page demandée avant la connexion si l'utilisateur y a droit, sinon sa page d'arrivée. */
    public static function afterLogin(User $user, ?string $intended): string
    {
        if ($intended) {
            try {
                if (self::allows($user, Route::getRoutes()->match(Request::create($intended)))) {
                    return $intended;
                }
            } catch (HttpExceptionInterface) {
                // Adresse inconnue : page d'arrivée
            }
        }

        return self::url($user);
    }

    private static function allows(User $user, RoutingRoute $route): bool
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware) || ! str_contains($middleware, ':')) {
                continue;
            }

            [$name, $values] = explode(':', $middleware, 2);

            if ($name === 'permission' && ! $user->canAny(explode('|', $values))) {
                return false;
            }
            if ($name === 'role' && ! $user->hasAnyRole(explode('|', $values))) {
                return false;
            }
        }

        return true;
    }
}
