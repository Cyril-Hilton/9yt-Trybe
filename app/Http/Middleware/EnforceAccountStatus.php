<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
class EnforceAccountStatus
{
    public function handle(Request $request, Closure $next)
    {
        $disabled = [];
        $company = Auth::guard('company')->user();
        if ($company && $company->is_suspended) $disabled['company'] = 'organization.login';
        $admin = Auth::guard('admin')->user();
        if ($admin && !$admin->is_active) $disabled['admin'] = 'admin.login';
        foreach ($disabled as $guard => $route) Auth::guard($guard)->logout();
        if ($disabled) {
            $request->session()->regenerate();
            if ($request->expectsJson()) return response()->json(['message' => 'This account is unavailable. Please sign in again.'], 401);
            $route = $request->is('admin/*') && isset($disabled['admin']) ? 'admin.login' : (isset($disabled['company']) ? 'organization.login' : 'admin.login');
            return redirect()->route($route)->with('error', 'This account is unavailable. Please contact support.');
        }
        return $next($request);
    }
}
