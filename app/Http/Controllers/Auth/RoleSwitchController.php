<?php
namespace App\Http\Controllers\Auth;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
class RoleSwitchController extends Controller
{
    public function switchToOrganizer(Request $request)
    {
        if (!Auth::guard('web')->check()) return redirect()->route('user.login');
        return redirect()->route('organization.login')->with('info', 'Sign in to your organizer account to continue.');
    }
    public function switchToUser(Request $request)
    {
        if (!Auth::guard('company')->check()) return redirect()->route('organization.login');
        return redirect()->route('user.login')->with('info', 'Sign in to your attendee account to continue.');
    }
}
