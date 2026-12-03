<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Audit;
use App\Support\PortalDomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;

/** Settings → Address & SSL: the portal's address, its certificate, and following a change. */
final class PortalDomainController extends Controller
{
    private const PAGE = '/settings?tab=domain';

    /** @return array<string, mixed> */
    public static function props(): array
    {
        return [
            'host' => PortalDomain::host(),
            'certificate' => PortalDomain::certificate(),
            'problem' => PortalDomain::problem(),
            'status' => PortalDomain::status(),
        ];
    }

    public function save(Request $request): RedirectResponse
    {
        $before = PortalDomain::host();
        try {
            $host = PortalDomain::request($request->only(['host', 'method', 'redirect', 'certificate', 'key']));
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $this->fail($e->getMessage(), self::PAGE);
        }
        // Never the certificate's key.
        Audit::log('update', 'setting', 'portal_domain', ['host' => $before], ['host' => $host, 'method' => (string) $request->input('method'), 'redirect' => $request->boolean('redirect')]);

        return $this->ok(self::PAGE, 'Started. This page shows the progress.');
    }

    public function status(): JsonResponse
    {
        return response()->json(PortalDomain::status())->header('Cache-Control', 'no-store');
    }
}
