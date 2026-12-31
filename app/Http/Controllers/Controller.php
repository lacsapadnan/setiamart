<?php

namespace App\Http\Controllers;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\DB;

class Controller extends BaseController
{
    use AuthorizesRequests, ValidatesRequests;

    /** Runs the delete as one transaction. Returns false, with nothing deleted, when other data still uses the record. */
    protected function deleteUnlessInUse(Closure $delete): bool
    {
        try {
            DB::transaction($delete);
        } catch (QueryException $e) {
            // 1451: the row is still referenced by a foreign key
            if (($e->errorInfo[1] ?? null) !== 1451) {
                throw $e;
            }

            return false;
        }

        return true;
    }
}
