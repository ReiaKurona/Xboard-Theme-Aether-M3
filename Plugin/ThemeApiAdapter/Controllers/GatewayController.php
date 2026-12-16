<?php

namespace Plugin\ThemeApiAdapter\Controllers;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use OpenSSLAsymmetricKey;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class GatewayController extends Controller
{
    private const RATE_STATUS = 136;

    private const OPERATIONS = [
        1 => ['GET', 'guest/comm/config'],
        2 => ['POST', 'passport/auth/login'],
        3 => ['POST', 'passport/auth/loginWithMailLink'],
        4 => ['GET', 'passport/auth/token2Login'],
        5 => ['POST', 'passport/auth/register'],
        6 => ['POST', 'passport/auth/forget'],
        7 => ['POST', 'passport/comm/sendEmailVerify'],
        8 => ['POST', 'passport/comm/pv'],
        101 => ['GET', 'user/info'],
        102 => ['GET', 'user/getSubscribe'],
        103 => ['GET', 'user/getStat'],
        104 => ['GET', 'user/comm/config'],
        105 => ['GET', 'user/stat/getTrafficLog'],
        106 => ['GET', 'user/notice/fetch'],
        107 => ['GET', 'user/server/fetch'],
        108 => ['GET', 'user/plan/fetch'],
        109 => ['GET', 'user/order/fetch'],
        110 => ['GET', 'user/order/detail'],
        111 => ['GET', 'user/order/check'],
        112 => ['GET', 'user/order/getPaymentMethod'],
        113 => ['POST', 'user/order/save'],
        114 => ['POST', 'user/order/checkout'],
        115 => ['POST', 'user/order/cancel'],
        116 => ['POST', 'user/coupon/check'],
        117 => ['GET', 'user/knowledge/fetch'],
        118 => ['GET', 'user/ticket/fetch'],
        119 => ['POST', 'user/ticket/save'],
        120 => ['POST', 'user/ticket/reply'],
        121 => ['POST', 'user/ticket/close'],
        122 => ['POST', 'user/ticket/withdraw'],
        123 => ['GET', 'user/invite/fetch'],
        124 => ['GET', 'user/invite/save'],
        125 => ['GET', 'user/invite/details'],
        126 => ['GET', 'user/getActiveSession'],
        127 => ['POST', 'user/removeActiveSession'],
        128 => ['POST', 'user/changePassword'],
        129 => ['GET', 'user/resetSecurity'],
        130 => ['POST', 'user/transfer'],
        131 => ['GET', 'user/telegram/getBotInfo'],
        132 => ['POST', 'user/gift-card/check'],
        133 => ['POST', 'user/gift-card/redeem'],
        134 => ['GET', 'user/gift-card/history'],
        135 => ['GET', 'user/gift-card/detail'],
        self::RATE_STATUS => ['GET', 'adaptive-user-rate/status'],
    ];

    public function publicKey(): Response
    {
        $details = openssl_pkey_get_details(TransportKey::load());
        abort_unless($details && isset($details['key']), 503);
        $spki = str_replace(['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----'], '', $details['key']);

        return $this->mark(response()->json(['public_key' => preg_replace('/\s+/', '', $spki)]));
    }

    public function dispatchGateway(Request $request, string $cipher): Response
    {
        $encoded = base64_decode(strtr($cipher, '-_', '+/'), true);
        if ($encoded === false || strlen($encoded) !== TransportKey::BYTES) {
            return $this->failure(404, '请求无效');
        }

        $operation = $this->decryptOperation($encoded, TransportKey::load());
        if ($operation === null) {
            return $this->failure(404, '请求无效');
        }
        if ($operation >= 100 && !$request->headers->has('Authorization')) {
            return $this->failure(401, '请先登录');
        }

        $query = $request->json('query', []);
        $body = $request->json('body', []);
        if (!is_array($query) || !is_array($body)) {
            return $this->failure(422, '请求参数无效');
        }
        if ($operation === self::RATE_STATUS && ($query || $body)) {
            return $this->failure(422, '请求参数无效');
        }
        unset($query['_method'], $body['_method']);

        [$method, $path] = self::OPERATIONS[$operation];
        $uri = '/api/v1/' . $path;
        if ($query) {
            $uri .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $content = $method === 'POST' ? json_encode((object) $body, JSON_THROW_ON_ERROR) : null;
        $headers = $request->server->all();
        unset($headers['HTTP_CONTENT_LENGTH'], $headers['CONTENT_LENGTH'], $headers['HTTP_X_HTTP_METHOD_OVERRIDE']);
        $headers['CONTENT_TYPE'] = 'application/json';
        $headers['HTTP_ACCEPT'] = $request->header('Accept') ?: 'application/json';
        if ($operation < 100) {
            unset($headers['HTTP_AUTHORIZATION'], $headers['REDIRECT_HTTP_AUTHORIZATION']);
        }
        $subRequest = Request::create($uri, $method, [], $request->cookies->all(), [], $headers, $content);
        if ($operation >= 100) {
            $subRequest->headers->set('Authorization', $request->header('Authorization'));
        }

        $originalRequest = app('request');
        app()->instance('request', $subRequest);
        try {
            $response = app('router')->dispatch($subRequest);
        } catch (ValidationException $exception) {
            return $this->mark(response()->json(['message' => '请检查输入', 'errors' => $exception->errors()], 422));
        } catch (ApiException $exception) {
            $status = (int) $exception->getCode();
            if ($status < 400 || $status >= 500) {
                report($exception);
                return $this->failure(502, '服务暂不可用');
            }
            $payload = ['message' => $exception->getMessage() ?: '请求失败'];
            if (is_array($exception->errors())) {
                $payload['errors'] = $exception->errors();
            }
            return $this->mark(response()->json($payload, $status));
        } catch (HttpExceptionInterface $exception) {
            return $this->failure(
                $exception->getStatusCode(),
                match ($exception->getStatusCode()) {
                    401, 403 => '登录已过期或无权执行此操作',
                    429 => '请求过于频繁，请稍后重试',
                    default => '请求失败',
                },
                array_intersect_key($exception->getHeaders(), array_flip(['Retry-After', 'retry-after'])),
            );
        } catch (\Throwable $exception) {
            report($exception);
            return $this->failure(502, '服务暂不可用');
        } finally {
            app()->instance('request', $originalRequest);
        }

        $status = $response->getStatusCode();
        if ($status >= 500 || ($status >= 300 && $status < 400 && $status !== 304)) {
            return $this->failure(502, '服务暂不可用');
        }
        if (in_array($status, [404, 405], true)) {
            return $this->failure($status, '请求无效');
        }
        $response->headers->remove('Location');
        $response->headers->remove('Content-Location');

        return $this->mark($response);
    }

    private function decryptOperation(string $encrypted, OpenSSLAsymmetricKey $key): ?int
    {
        if (!openssl_private_decrypt($encrypted, $plaintext, $key, OPENSSL_PKCS1_OAEP_PADDING)) {
            return null;
        }
        if (!preg_match('/\A[1-9][0-9]{0,2}\z/', $plaintext)) {
            return null;
        }
        $operation = (int) $plaintext;

        return isset(self::OPERATIONS[$operation]) ? $operation : null;
    }

    private function failure(int $status, string $message, array $headers = []): Response
    {
        return $this->mark(response()->json(['message' => $message], $status, $headers));
    }

    private function mark(Response $response): Response
    {
        $response->headers->set('X-Theme-Transport', '1');
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
