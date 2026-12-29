<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Libraries\Api\ApiResponder;
use CodeIgniter\Controller;
use Config\Services;

/**
 * Controller dasar untuk seluruh endpoint API eksternal.
 *
 * Layer: Controller. Menyediakan akses ke pembentuk respons JSON standar dan
 * tidak membolehkan aturan bisnis; semua logika didelegasikan ke layer Service.
 */
abstract class BaseApiController extends Controller
{
    /**
     * Mengambil pembentuk respons JSON standar API.
     *
     * @return ApiResponder responder envelope JSON API
     */
    protected function responder(): ApiResponder
    {
        return Services::apiResponder();
    }
}
