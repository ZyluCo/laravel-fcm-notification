<?php

namespace Benwilkins\FCM;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Notifications\Notification;
use Benwilkins\FCM\TokenManager;

/**
 * Class FcmChannel.
 */
class FcmChannel
{
    /**
     * @var Client
     */
    private $client;

    /**
     * @var TokenManager
     */
    private $tokenManager;

    /**
     * @var string
     */
    private $projectId;

    /**
     * FcmChannel constructor.
     *
     * @param Client $client
     * @param TokenManager $tokenManager
     * @param string $projectId The Firebase project ID.
     */
    public function __construct(Client $client, TokenManager $tokenManager, string $projectId)
    {
        $this->client = $client;
        $this->tokenManager = $tokenManager;
        $this->projectId = $projectId;
    }

    /**
     * Send the notification.
     *
     * @param mixed $notifiable
     * @param Notification $notification
     * @return mixed
     */
    public function send($notifiable, Notification $notification)
    {
        /** @var FcmMessage $message */
        $message = $notification->toFcm($notifiable);

        if (is_null($message->getTo()) && is_null($message->getCondition())) {
            if (! $to = $notifiable->routeNotificationFor('fcm', $notification)) {
                return;
            }

            $message->to($to);
        }

        $responseArray = [];

        // Get the OAuth 2.0 token from the TokenManager
        $accessToken = $this->tokenManager->getAccessToken();

        // Build the FCM URL dynamically with the provided project ID
        $apiUrl = "https://fcm.googleapis.com/v1/projects/{$this->projectId}/messages:send";

        // The FCM v1 API accepts exactly one token per request, so a list of
        // device tokens is sent one request at a time. Each send is isolated so
        // a stale token cannot stop delivery to the user's other devices.
        if (is_array($message->getTo())) {
            $tokens = array_values(array_unique(array_filter($message->getTo(), function ($token) {
                return is_string($token) && $token !== '';
            })));

            foreach ($tokens as $token) {
                $message->to($token);
                $responseArray[] = $this->post($apiUrl, $accessToken, $message);
            }
        } else {
            $responseArray[] = $this->post($apiUrl, $accessToken, $message);
        }

        return $responseArray;
    }

    /**
     * Send one formatted message to the FCM v1 endpoint.
     *
     * A failed send returns `error` (the exception message, as before) plus the
     * `token` it was sent to, the HTTP `status` and the FCM `error_code` (for
     * example UNREGISTERED), so callers can tell which token to drop.
     *
     * @param string $apiUrl
     * @param string $accessToken
     * @param FcmMessage $message
     * @return array|null
     */
    private function post(string $apiUrl, $accessToken, FcmMessage $message)
    {
        try {
            $response = $this->client->post($apiUrl, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $accessToken,
                    'Content-Type'  => 'application/json',
                ],
                'body' => $message->formatData(),
            ]);

            return json_decode($response->getBody(), true);
        } catch (\Exception $e) {
            $response = $e instanceof RequestException ? $e->getResponse() : null;

            return [
                'error'      => $e->getMessage(),
                'token'      => is_string($message->getTo()) ? $message->getTo() : null,
                'status'     => $response ? $response->getStatusCode() : null,
                'error_code' => $response ? $this->errorCode((string) $response->getBody()) : null,
            ];
        }
    }

    /**
     * The FCM error code of a v1 error body: the `errorCode` of the FcmError
     * detail (UNREGISTERED, INVALID_ARGUMENT, ...), else the general `status`.
     *
     * @param string $body
     * @return string|null
     */
    private function errorCode(string $body)
    {
        $error = json_decode($body, true)['error'] ?? null;

        if (! is_array($error)) {
            return null;
        }

        foreach ($error['details'] ?? [] as $detail) {
            if (is_array($detail) && isset($detail['errorCode']) && is_string($detail['errorCode'])) {
                return $detail['errorCode'];
            }
        }

        return isset($error['status']) && is_string($error['status']) ? $error['status'] : null;
    }
}
