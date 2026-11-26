<?php

function apiResponse($status, $message, $payload = null)
{
    return [
        'status' => $status,
        'message' => $message,
        'payload' => $payload,
    ];
}

function apiJsonBody()
{
    $rawBody = file_get_contents('php://input');
    if ($rawBody === false || trim($rawBody) === '') {
        throw new InvalidArgumentException('A kérés törzse nem lehet üres.');
    }

    $body = json_decode($rawBody, true);
    if (!is_array($body) || json_last_error() !== JSON_ERROR_NONE) {
        throw new InvalidArgumentException('Érvénytelen JSON kérés.');
    }

    return $body;
}

function apiRunAuthenticated($conn, $permissionId, callable $handler)
{
    header('Content-Type: application/json; charset=utf-8');

    global $secretkey;
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    preg_match('/Bearer\s+(\S+)/', $authorization, $matches);
    $auth = new Auth($conn, $matches[1] ?? null, $secretkey);
    $access = $auth->authenticate($permissionId);

    if (!is_array($access) || ($access['status'] ?? 401) !== 200) {
        $response = apiResponse(
            is_array($access) ? (int)($access['status'] ?? 401) : 401,
            is_array($access) ? ($access['message'] ?? 'Hitelesítés sikertelen.') : 'Érvénytelen vagy hiányzó hitelesítés.'
        );
        http_response_code($response['status'] ?? 401);
        echo json_encode($response);
        return;
    }

    try {
        $response = $handler($access['data']);
        if (!is_array($response) || !isset($response['status'], $response['message'])) {
            throw new RuntimeException('Az API handler érvénytelen választ adott.');
        }
    } catch (InvalidArgumentException $exception) {
        $response = apiResponse(400, $exception->getMessage());
    } catch (OutOfBoundsException $exception) {
        $response = apiResponse(404, $exception->getMessage());
    } catch (PDOException $exception) {
        error_log($exception->getMessage());
        $response = (string)$exception->getCode() === '23000'
            ? apiResponse(409, 'Az adat ütközik egy meglévő rekorddal vagy hivatkozási szabállyal.')
            : apiResponse(500, 'Adatbázis-művelet sikertelen.');
    } catch (Throwable $exception) {
        error_log($exception->getMessage());
        $response = apiResponse(500, 'Belső szerverhiba.');
    }

    http_response_code($response['status']);
    echo json_encode($response);
}

function apiPositiveId($value, $fieldName = 'id')
{
    if ((!is_int($value) && !is_string($value)) ||
        filter_var($value, FILTER_VALIDATE_INT) === false || (int)$value < 1) {
        throw new InvalidArgumentException("Érvénytelen $fieldName.");
    }

    return (int)$value;
}

function apiPositiveInteger($value, $fieldName, $default)
{
    if ($value === null) {
        return $default;
    }
    if ((!is_int($value) && !is_string($value)) ||
        filter_var($value, FILTER_VALIDATE_INT) === false || (int)$value < 1) {
        throw new InvalidArgumentException("Érvénytelen $fieldName.");
    }

    return (int)$value;
}
