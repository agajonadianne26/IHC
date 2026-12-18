<?php
declare(strict_types=1);

function ihc_request_id(): string
{
    return bin2hex(random_bytes(8));
}

function ihc_log_exception(Throwable $error, string $code, string $requestId, array $context = []): void
{
    $contextJson = $context === [] ? '' : ' context=' . json_encode($context, JSON_UNESCAPED_SLASHES);
    error_log(sprintf(
        '[IHC][request=%s][code=%s]%s %s: %s%s',
        $requestId,
        $code,
        $contextJson,
        get_class($error),
        $error->getMessage(),
        "\n" . $error->getTraceAsString()
    ));
}

function ihc_api_error(
    string $code,
    string $safeMessage,
    int $status = 500,
    ?Throwable $error = null,
    array $context = []
): void {
    $requestId = ihc_request_id();
    if ($error !== null) {
        ihc_log_exception($error, $code, $requestId, $context);
    }

    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode([
        'success' => false,
        'message' => $safeMessage,
        'error' => [
            'code' => $code,
            'message' => $safeMessage,
            'requestId' => $requestId,
        ],
    ], JSON_UNESCAPED_SLASHES);
    exit;
}
