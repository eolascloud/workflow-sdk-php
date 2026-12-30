<?php

namespace Eolas\Workflow;

/** Signs what lets somebody connect to a workflow. Only use it on your server: it needs the secret. */
class Token
{
    /** Eolas Cloud refuses tokens that live longer than this many seconds. */
    const MAX_TTL = 3600;

    /**
     * A one-time access token.
     *
     * @param int    $ttl   Seconds it stays valid, 1 to 3600.
     * @param string $scope '' sees every run of the workflow: only for your own servers and dashboards.
     *                      'own' sees and controls only the runs it starts: for signed-in people.
     *                      For anonymous visitors, use forVisitor().
     */
    public static function create(string $publicToken, string $secret, int $ttl = 60, string $scope = ''): string
    {
        if ($scope !== '' && $scope !== 'own') {
            throw new \InvalidArgumentException("Unknown token scope $scope");
        }
        return self::sign($publicToken, $secret, $ttl, $scope);
    }

    /**
     * Lets one visitor's browser start one run, with inputs you choose here. The visitor can't
     * read or change them, and never sees prompts or step outputs.
     *
     * In the page: `new EolasWorkflowClient({ url, accessToken: token, reconnect: false })`, then
     * `await client.connect()` and `await client.run(inputs)`, with the JavaScript SDK.
     *
     * @return array{token: string, inputs: array{sealed: string}}
     */
    public static function forVisitor(string $publicToken, string $secret, array $inputs, int $ttl = 300): array
    {
        $nonce = random_bytes(12);
        $tag = '';
        $data = function_exists('openssl_encrypt') ? openssl_encrypt(
            Json::encode((object) $inputs),
            'aes-256-gcm',
            hash_hmac('sha256', 'eolas:run-inputs', $secret, true),
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $publicToken
        ) : false;
        if ($data === false) {
            throw new EolasException("The OpenSSL extension of PHP is needed for visitors' tokens.");
        }
        $sealed = base64_encode($nonce . $data . $tag);
        return [
            'token' => self::sign($publicToken, $secret, $ttl, 'once-' . hash('sha256', $sealed)),
            'inputs' => ['sealed' => $sealed],
        ];
    }

    private static function sign(string $publicToken, string $secret, int $ttl, string $scope): string
    {
        if ($publicToken === '' || $secret === '') {
            throw new \InvalidArgumentException('The public token and the secret are required');
        }
        if ($ttl < 1 || $ttl > self::MAX_TTL) {
            throw new \InvalidArgumentException('The lifetime must be from 1 to ' . self::MAX_TTL . ' seconds');
        }
        $expiry = time() + $ttl;
        $signed = $scope === '' ? "$publicToken:$expiry" : "$publicToken:$expiry:$scope";
        return ($scope === '' ? "$expiry." : "$expiry.$scope.") . hash_hmac('sha256', $signed, $secret);
    }
}
