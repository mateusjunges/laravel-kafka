<?php declare(strict_types=1);

namespace Junges\Kafka\Consumers;

use Closure;
use InvalidArgumentException;
use Junges\Kafka\Contracts\Consumer;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Contracts\Handler;
use Junges\Kafka\Contracts\Middleware;
use LogicException;
use Throwable;

/** Passes each consumed message through the middlewares to the handler. */
final class MessageHandler
{
    private readonly Closure|Handler $handler;

    /** The handler wrapped by the middlewares, built on the first message and reused for the next ones. */
    private ?Closure $pipeline = null;

    /**
     * @param  list<Middleware|callable|class-string<Middleware>>  $middlewares
     * @param  (Closure(ConsumerMessage, Throwable): void)|null  $onFailure
     */
    public function __construct(
        Closure|Handler $handler,
        private readonly array $middlewares = [],
        private readonly ?Closure $onFailure = null,
    ) {
        $this->handler = $handler;
    }

    /**
     * Turn one middleware, or a list of them, into a list, checking each one is a middleware, so a mistake fails when
     * the middleware is registered instead of on the first message. An array is always a list, so a method of an
     * object is given with the first class callable syntax, like $object->method(...).
     *
     * @internal
     *
     * @param  array<Middleware|callable|class-string<Middleware>>|Middleware|callable|class-string<Middleware>  $middleware
     * @return list<Middleware|callable|class-string<Middleware>>
     *
     * @throws InvalidArgumentException
     */
    public static function middlewareList(array|Middleware|callable|string $middleware): array
    {
        $middlewares = is_array($middleware) ? array_values($middleware) : [$middleware];

        foreach ($middlewares as $entry) {
            $valid = $entry instanceof Middleware
                || (is_string($entry) && (is_subclass_of($entry, Middleware::class) || is_callable($entry)))
                || (is_object($entry) && is_callable($entry));

            if (! $valid) {
                throw new InvalidArgumentException('Middlewares must be Middleware instances or class names, closures or invokable objects, ['.get_debug_type($entry).'] given. Give a method with the first class callable syntax, like $object->method(...).');
            }
        }

        return $middlewares;
    }

    public function handle(ConsumerMessage $message, Consumer $consumer): void
    {
        ($this->pipeline ??= $this->buildPipeline())($message, $consumer);
    }

    /** Notify that a message failed, once its retries are used. */
    public function failed(ConsumerMessage $message, Throwable $exception): void
    {
        if ($this->onFailure instanceof Closure) {
            ($this->onFailure)($message, $exception);
        }
    }

    /** Wrap the handler in the middlewares, so the first middleware runs first. */
    private function buildPipeline(): Closure
    {
        $pipeline = Closure::fromCallable($this->handler);

        foreach (array_reverse($this->middlewares) as $middleware) {
            $middleware = $this->resolveMiddleware($middleware);
            $next = $pipeline;

            $pipeline = static fn (mixed $message, Consumer $consumer): mixed => $middleware(
                $message,
                static fn (mixed $message): mixed => $next($message, $consumer),
            );
        }

        return $pipeline;
    }

    private function resolveMiddleware(Middleware|string|callable $middleware): callable
    {
        return match (true) {
            is_string($middleware) && is_subclass_of($middleware, Middleware::class) => app($middleware),
            $middleware instanceof Middleware, is_callable($middleware) => $middleware,
            default => throw new LogicException('Invalid middleware.'),
        };
    }
}
