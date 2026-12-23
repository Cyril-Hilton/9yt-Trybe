<?php

namespace App\Http\Controllers\Staff;

use App\Http\Controllers\Controller;
use App\Models\OrganizationStaff;
use App\Services\MnotifyService;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StaffAuthController extends Controller
{
    protected $mnotify;

    public function __construct(MnotifyService $mnotify)
    {
        $this->mnotify = $mnotify;
    }

    /**
     * Show phone login form
     */
    public function showLoginForm()
    {
        return view('staff.auth.login');
    }

    /**
     * Send OTP to phone
     */
    public function sendOTP(Request $request)
    {
        $validated = $request->validate([
            'phone' => 'required|string',
        ]);

        $rawPhone = $validated['phone'];
        $normalizedPhone = PhoneNumber::normalize($rawPhone) ?? $rawPhone;

        $staff = OrganizationStaff::where('phone', $normalizedPhone)
            ->orWhere('phone', $rawPhone)
            ->first();

        if (!$staff) {
            return back()->withErrors(['phone' => 'Phone number not found.']);
        }

        if ($staff->status !== 'active') {
            return back()->withErrors(['phone' => 'Your account has been suspended. Contact your organizer.']);
        }

        // Generate and save OTP
        $otp = $staff->generateOTP();

        // Send OTP via mNotify SMS
        $message = "Your 9yt !Trybe Scanner verification code is: {$otp}. Valid for 10 minutes. Do not share this code.";
        $smsResult = $this->mnotify->sendSMS($normalizedPhone, $message);

        if ($smsResult['success']) {
            \Log::info('Scanner verification message sent.');

            return back()->with([
                'otp_sent' => true,
                'phone' => $rawPhone,
                'message' => "Verification code sent to {$rawPhone}"
            ]);
        }

        $staff->update(['otp_code' => null, 'otp_expires_at' => null]);
        \Log::warning('Scanner verification message could not be delivered.');
        return back()->withErrors(['phone' => 'We couldn’t send your verification code. Please try again shortly.'])
            ->withInput(['phone' => $rawPhone]);
    }

    /**
     * Verify OTP and login
     */
    public function verifyOTP(Request $request)
    {
        $validated = $request->validate([
            'phone' => 'required|string',
            'otp' => 'required|string|size:6',
        ]);

        $rawPhone = $validated['phone'];
        $normalizedPhone = PhoneNumber::normalize($rawPhone) ?? $rawPhone;

        $staff = OrganizationStaff::where('phone', $normalizedPhone)
            ->orWhere('phone', $rawPhone)
            ->first();

        if (!$staff) {
            return back()->withErrors(['otp' => 'Invalid verification code.']);
        }

        if (!$staff->isActive()) {
            return back()->withErrors(['otp' => 'Your scanner account is unavailable. Contact your organizer.']);
        }

        if (!$staff->verifyOTP($validated['otp'])) {
            return back()->withErrors(['otp' => 'Invalid or expired verification code.']);
        }

        // Login staff
        $request->session()->regenerate();
        Auth::guard('staff')->login($staff);

        return redirect()->route('staff.scanner');
    }

    /**
     * Logout staff
     */
    public function logout(Request $request)
    {
        Auth::guard('staff')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('staff.login')->with('message', 'Logged out successfully.');
    }
}
