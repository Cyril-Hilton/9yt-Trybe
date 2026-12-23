<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Services\MnotifyService;
use App\Support\PhoneNumber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CompanyOTPController extends Controller
{
    protected $mnotify;

    public function __construct(MnotifyService $mnotify)
    {
        $this->mnotify = $mnotify;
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

        $company = Company::where('phone', $normalizedPhone)
            ->orWhere('phone', $rawPhone)
            ->first();

        if (!$company) {
            return back()->withErrors(['phone' => 'Phone number not found.']);
        }

        if ($company->is_suspended) {
            return back()->withErrors(['phone' => 'Your account has been suspended. Please contact support.']);
        }

        // Generate and save OTP
        $otp = $company->generateOTP();

        // Send OTP via mNotify SMS
        $message = "Your 9yt !Trybe verification code is: {$otp}. Valid for 10 minutes. Do not share this code.";
        try { $smsResult = $this->mnotify->sendSMS($normalizedPhone, $message); }
        catch (\Throwable $e) { $smsResult = ['success' => false]; }

        if ($smsResult['success']) {
            \Log::info('Verification message delivered.');

            return back()->with([
                'otp_sent' => true,
                'phone' => $rawPhone,
                'message' => "Verification code sent to {$rawPhone}"
            ]);
        }

        // A delivery failure must never reveal or leave a usable login secret.
        Company::whereKey($company->id)->where('otp_code', $otp)
            ->update(['otp_code' => null, 'otp_expires_at' => null]);
        \Log::warning('Verification message could not be delivered.');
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

        $company = Company::where('phone', $normalizedPhone)
            ->orWhere('phone', $rawPhone)
            ->first();

        if (!$company) {
            return back()->withErrors(['otp' => 'Invalid verification code.']);
        }

        if ($company->is_suspended) return back()->withErrors(['otp' => 'This account is unavailable.']);

        if (!$company->verifyOTP($validated['otp'])) {
            return back()->withErrors(['otp' => 'Invalid or expired verification code.']);
        }

        // Login company
        $request->session()->regenerate();
        Auth::guard('company')->login($company);

        return redirect()->route('organization.dashboard')->with('success', 'Logged in successfully!');
    }
}
