<?php

declare(strict_types=1);

namespace Cms\Controllers\Public;

use Cms\Commerce\Stripe;
use Cms\Http\Cache;

/**
 * POST /webhooks/stripe — WHAT STRIPE TELLS THIS SHOP (`Commerce\Stripe`).
 *
 * Signed with the endpoint's secret, or refused with a 400 and nothing done:
 * no cookie or form token rides on it, so the signature is its only door.
 * An event Stripe sends again finds its work done and changes nothing. One
 * that finds its order busy with other news of it is answered 503, so Stripe
 * sends it again later.
 */
final class StripeController
{
    public function webhook(array $vars = []): void
    {
        Cache::noStore();
        header('Content-Type: application/json');
        $event = Stripe::verify((string) file_get_contents('php://input'), (string) ($_SERVER['HTTP_STRIPE_SIGNATURE'] ?? ''));
        if ($event === null) {
            http_response_code(400);
            echo '{"received":false}';
            return;
        }
        $did = Stripe::handle($event);
        if ($did === 'busy') {
            http_response_code(503);
        }
        echo json_encode(['received' => $did !== 'busy', 'did' => $did]);
    }
}
