<?php

namespace App\Exceptions;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** turns exceptions into responses; a 500 shows where the exception was thrown and the first frames of its trace */
class Handler implements ExceptionHandler
{
    public array $reported = [];

    public function report(Throwable $e)
    {
        $this->reported[] = get_class($e);
    }

    public function shouldReport(Throwable $e)
    {
        return !$e instanceof ValidationException && !$e instanceof HttpExceptionInterface && !$e instanceof ModelNotFoundException;
    }

    public function render($request, Throwable $e)
    {
        if ($e instanceof ValidationException) {
            return new JsonResponse(['message' => $e->getMessage(), 'errors' => $e->errors()], $e->status);
        }
        if ($e instanceof ModelNotFoundException) {
            return new JsonResponse(['message' => 'No ' . class_basename($e->getModel()) . ' ' . implode(',', $e->getIds())], 404);
        }
        if ($e instanceof HttpExceptionInterface) {
            return new Response('<h1>' . $e->getStatusCode() . '</h1><p>' . e(get_class($e)) . '</p>', $e->getStatusCode());
        }
        $frames = [];
        foreach (array_slice($e->getTrace(), 0, 4) as $f) {
            $frames[] = ($f['class'] ?? '') . ($f['type'] ?? '') . preg_replace('/^\{closure.*/', '{closure}', $f['function']) . ' @ ' . basename($f['file'] ?? '?') . ':' . ($f['line'] ?? '?');
        }
        return new JsonResponse([
            'error' => get_class($e),
            'message' => $e->getMessage(),
            'at' => basename($e->getFile()) . ':' . $e->getLine(),
            'trace' => $frames,
        ], 500);
    }

    public function renderForConsole($output, Throwable $e)
    {
    }
}
