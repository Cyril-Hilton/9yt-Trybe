<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Services\Operations\OperationsAgent;
class OperationsController extends Controller {
 public function index(OperationsAgent $agent){abort_unless(auth('admin')->user()?->isSuperAdmin(),403);return view('admin.operations.index',['snapshot'=>$agent->snapshot()]);}
}
