<?php
declare(strict_types=1);

namespace MiPro\Http;

use MiPro\ApproveFlowService;
use MiPro\Auth;
use MiPro\Helpers;
use MiPro\RadarService;
use MiPro\Security;

/**
 * «الرادار» (GET /radar) and «الاعتماد» (GET /orders/{id}/approve-flow) — read-only pages (owner decision 2026-12-09).
 * They display what RadarService / ApproveFlowService computed and link / post to the EXISTING routes only; they have
 * their own visual identity (public/assets/css/radar.css), so they are rendered without the app layout.
 * Authentication: public/index.php reaches this controller only after the signed-in check (like every page).
 */
final class RadarController
{
    public static function handle(string $routePath, string $method, RadarService $radar, ApproveFlowService $flow): bool
    {
        if ($method !== 'GET') {
            return false;
        }

        if ($routePath === '/radar') {
            $tab = (string)($_GET['tab'] ?? 'radar');
            if (!in_array($tab, ['radar', 'decisions'], true)) {
                $tab = 'radar';
            }
            $pickId = (int)($_GET['pick'] ?? 0);
            $data = $radar->radar();
            Helpers::render('radar/index', [
                'pageTitle'    => 'الرادار',
                'tab'          => $tab,
                'stats'        => $radar->stats(),
                'dots'         => $data['dots'],
                'olapAvailable'=> $data['olap_available'],
                'today'        => $data['today'],
                'pick'         => $pickId > 0 ? $radar->pick($pickId) : null,
                'pickId'       => $pickId,
                'decisions'    => $tab === 'decisions' ? $radar->decisions() : [],
                'formula'      => RadarService::formulaLines(),
                'flashes'      => Security::pullFlashes(),
                'currentUser'  => Auth::user(),
            ], false);
            return true;
        }

        if (preg_match('#^/orders/([0-9]+)/approve-flow$#', $routePath, $m) === 1) {
            $view = $flow->build((int)$m[1]);
            if ($view === null) {
                http_response_code(404);
                Helpers::render('errors/404', ['pageTitle' => 'أمر العمل غير موجود']);
                return true;
            }
            Helpers::render('orders/approve_flow', [
                'pageTitle'   => 'مسار الاعتماد — أمر ' . $view['order']['wo_number'],
                'flow'        => $view,
                'flashes'     => Security::pullFlashes(),
                'currentUser' => Auth::user(),
            ], false);
            return true;
        }

        return false;
    }
}
