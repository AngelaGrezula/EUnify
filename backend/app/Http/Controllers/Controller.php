<?php
namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;

abstract class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;

    /** One consistent success envelope for every endpoint (Decision A14). */
    protected function ok($data = null, array $meta = [], int $status = 200)
    {
        $payload = ['success' => true, 'data' => $data];
        if ($meta) $payload['meta'] = $meta;
        return response()->json($payload, $status);
    }

    protected function fail(string $code, string $message, int $status = 400, $details = null)
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== null) $error['details'] = $details;
        return response()->json(['success' => false, 'error' => $error], $status);
    }
}
