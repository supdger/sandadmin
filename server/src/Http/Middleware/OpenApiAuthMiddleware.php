<?php

declare(strict_types=1);

namespace Sandadmin\Http\Middleware;

use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Module\OpenPlatform\ApiAuthException;
use Sandadmin\Module\OpenPlatform\ApiSignatureVerifier;
use Sandadmin\Module\OpenPlatform\OpenApiContext;
use Sandadmin\Module\OpenPlatform\SignedApiRequest;
use Webman\Http\Request;
use Webman\Http\Response;
use Webman\MiddlewareInterface;

/** 开放平台网关验签中间件；身份写请求作用域并在 finally 清掉，避免常驻进程跨请求泄漏。 */
final readonly class OpenApiAuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        private ApiSignatureVerifier $verifier,
        private string $scope,
        private OpenApiContext $context = new OpenApiContext(),
    ) {
    }

    public function process(Request $request, callable $handler): Response
    {
        try {
            $identity = $this->verifier->verify($this->signed($request), $this->scope);
            $this->context->set($identity);
            if (!$handler instanceof \Closure) {
                throw new \RuntimeException(ErrorText::detail('webman_middleware_next_closure_required'));
            }
            // 显式调用 Closure::__invoke：webman 的 callable 接缝在编译友好写法下落到确定方法。
            $response = $handler->__invoke($request);
            if (!$response instanceof Response) {
                throw new \RuntimeException(ErrorText::detail('open_api_middleware_response_required'));
            }
            return $response;
        } catch (ApiAuthException $error) {
            return new Response($error->status, ['content-type' => 'application/json; charset=utf-8'], (string) json_encode([
                'code' => strtoupper($error->reason),
                'message' => $error->getMessage(),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } finally {
            $this->context->clear();
        }
    }

    private function signed(Request $request): SignedApiRequest
    {
        return new SignedApiRequest(
            $this->header($request, 'x-sand-key-id'),
            $request->method(),
            $request->uri(),
            $request->rawBody(),
            $this->header($request, 'x-sand-timestamp'),
            $this->header($request, 'x-sand-nonce'),
            $this->header($request, 'x-sand-signature'),
        );
    }

    private function header(Request $request, string $name): string
    {
        $value = $request->header($name);
        if (!is_string($value) || trim($value) === '') {
            throw new ApiAuthException(ErrorText::detail('signature_headers_incomplete'), 'signature_header_missing');
        }
        return trim($value);
    }
}
