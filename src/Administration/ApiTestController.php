<?php

declare(strict_types=1);

namespace Turmite\ShopwarePayment\Administration;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Turmite\ShopwarePayment\Settings;
use Turmite\TurmiteException;

/**
 * Checks the URL and the API key for the test button in the settings.
 */
class ApiTestController
{
    #[Route(path: '/api/_action/turmite/test', name: 'api.action.turmite.test', defaults: ['_routeScope' => ['api'], '_acl' => ['system_config:update']], methods: ['POST'])]
    public function test(Request $request): JsonResponse
    {
        try {
            $client = Settings::makeClient(trim($request->request->getString('serverUrl')), trim($request->request->getString('apiKey')));

            return new JsonResponse(['ok' => true, 'coins' => $client->merchantCoins()]);
        } catch (TurmiteException $e) {
            return new JsonResponse(['ok' => false, 'reason' => $e->status === 401 ? 'key' : 'server', 'message' => $e->getMessage()]);
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['ok' => false, 'reason' => 'settings', 'message' => $e->getMessage()]);
        }
    }
}
