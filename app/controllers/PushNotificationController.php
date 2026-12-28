<?php

class PushNotificationController extends Controller
{
    private $subscriptionModel;

    public function __construct()
    {
        $this->subscriptionModel = $this->model('PushSubscription');
    }

    public function vapidKey()
    {
        AuthMiddleware::authenticate();
        try {
            $publicKey = (new WebPushSender())->getPublicKey();
        } catch (RuntimeException $error) {
            error_log('Web Push configuration error: ' . $error->getMessage());
            ResponseHelper::error('Web Push is not configured on this server', 503);
        }

        ResponseHelper::success('Web Push public key fetched successfully', [
            'public_key' => $publicKey,
        ], 200, ['public_key' => $publicKey]);
    }

    public function subscriptions()
    {
        $user = AuthMiddleware::authenticate();
        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $data = $this->getData();

        if ($method === 'POST') {
            $endpoint = trim(is_string($data['endpoint'] ?? null) ? $data['endpoint'] : '');
            $keys = $data['keys'] ?? null;
            $p256dh = is_array($keys) && is_string($keys['p256dh'] ?? null) ? $keys['p256dh'] : '';
            $auth = is_array($keys) && is_string($keys['auth'] ?? null) ? $keys['auth'] : '';
            $decodedPublicKey = strlen($p256dh) <= 100 ? WebPushSender::decodeBase64Url($p256dh) : false;
            $decodedAuth = strlen($auth) <= 32 ? WebPushSender::decodeBase64Url($auth) : false;

            if (
                !WebPushSender::isSupportedEndpoint($endpoint)
                || !is_string($decodedPublicKey)
                || strlen($decodedPublicKey) !== 65
                || $decodedPublicKey[0] !== "\x04"
                || !is_string($decodedAuth)
                || strlen($decodedAuth) !== 16
            ) {
                ResponseHelper::error('Invalid Web Push subscription', 400, [
                    'subscription' => 'A supported HTTPS endpoint and valid encryption keys are required.',
                ]);
            }

            if (!$this->subscriptionModel->save($user->user_id, $endpoint, $p256dh, $auth)) {
                ResponseHelper::error('Unable to save Web Push subscription', 500);
            }

            ResponseHelper::success('Web Push subscription saved', null, 201);
        }

        if ($method === 'DELETE') {
            $endpoint = trim(is_string($data['endpoint'] ?? null) ? $data['endpoint'] : '');
            if (!WebPushSender::isSupportedEndpoint($endpoint)) {
                ResponseHelper::error('A valid Web Push endpoint is required', 400);
            }

            $this->subscriptionModel->deleteByEndpoint($endpoint, $user->user_id);
            ResponseHelper::success('Web Push subscription removed', null, 200);
        }

        ResponseHelper::error('Method Not Allowed', 405);
    }
}
?>
