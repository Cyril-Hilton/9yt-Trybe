<?php

namespace App\Http\Controllers;

use App\Models\ChatMessage;
use App\Services\SupportChatService;
use App\Services\SupportScreenshotService;
use Illuminate\Http\Request;
use function Illuminate\Support\defer;

class ChatController extends Controller
{
    /**
     * Store a new chat message
     */
    public function store(Request $request, SupportChatService $support, ?SupportScreenshotService $screenshots = null)
    {
        $screenshots ??= app(SupportScreenshotService::class);
        $isAuthenticated = auth()->check() || auth('company')->check();

        // Different validation rules based on authentication status
        $rules = [
            'message' => 'required_without:screenshot|nullable|string|max:1000',
            'screenshot' => 'nullable|file|mimes:png,jpg,jpeg,webp|max:3072',
            'timezone' => 'nullable|string|max:64',
        ];

        // Guests can chat without contact details; email is needed only for follow-up.
        if (! $isAuthenticated) {
            $rules['name'] = 'nullable|string|max:255';
            $rules['email'] = 'nullable|email|max:255';
        }

        $request->validate($rules, [
            'message.required_without' => 'Write a message or attach a screenshot.',
            'message.max' => 'Keep your message under 1,000 characters.',
            'screenshot.mimes' => 'Use a PNG, JPG or WebP screenshot.',
            'screenshot.max' => 'Choose a screenshot smaller than 3 MB.',
            'name.required' => 'Please enter your name so support knows who to reply to.',
            'email.required' => 'Please enter an email address for replies.',
            'email.email' => 'Please check your email address.',
        ]);
        $screenshotPath = $request->hasFile('screenshot') ? $screenshots->store($request->file('screenshot')) : null;

        try {
            // Get name and email for the message
            $name = $request->name;
            $email = $request->email;

            if (auth()->check()) {
                $name = auth()->user()->name;
                $email = auth()->user()->email;
            } elseif (auth('company')->check()) {
                $name = auth('company')->user()->name;
                $email = auth('company')->user()->email;
            }

            $chatMessage = ChatMessage::create([
                'user_id' => auth()->check() ? auth()->id() : null,
                'company_id' => ! auth()->check() && auth('company')->check() ? auth('company')->id() : null,
                'session_id' => ! $isAuthenticated ? session()->getId() : null,
                'name' => $name,
                'email' => $email,
                'message' => trim((string) $request->message) ?: 'Screenshot attached for support review.',
                'screenshot_path' => $screenshotPath,
            ]);

            try {
                $support->reply($chatMessage, auth()->check() ? 'member' : (auth('company')->check() ? 'organizer' : 'guest'), $request->input('timezone'));
            } catch (\Throwable $exception) {
                \Log::warning('Automated chat reply unavailable.', [
                    'chat_id' => $chatMessage->id,
                    'error_type' => class_basename($exception),
                ]);
            }

            if ($chatMessage->status === 'pending') {
                defer(fn () => ChatMessage::notifyAdmin($chatMessage));
            }

            return response()->json([
                'success' => true,
                'message' => $chatMessage->admin_reply ? 'Support reply received.' : 'Your message has been saved for support review.',
                'chat' => $this->publicMessage($chatMessage),
            ]);
        } catch (\Exception $e) {
            $screenshots->delete($screenshotPath);
            \Log::error('Chat message failed.', ['error_type' => class_basename($e)]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to send message. Please try again.',
            ], 500);
        }
    }

    /**
     * Get user's chat history
     */
    public function history(Request $request)
    {
        $query = ChatMessage::query();

        if (auth()->check()) {
            $query->where('user_id', auth()->id());
        } elseif (auth('company')->check()) {
            $query->where('company_id', auth('company')->id());
        } else {
            // Guest users - use session ID
            $query->where('session_id', session()->getId());
        }

        $messages = $query->latest()->limit(100)->get()->map(fn (ChatMessage $message) => $this->publicMessage($message));

        return response()->json([
            'messages' => $messages,
        ]);
    }

    /**
     * Mark message as read by user
     */
    public function markRead($id)
    {
        $chatMessage = ChatMessage::findOrFail($id);

        // Verify ownership
        if (! $this->owns($chatMessage)) {
            abort(403);
        }

        $chatMessage->markAsRead();

        return response()->json([
            'success' => true,
        ]);
    }

    private function publicMessage(ChatMessage $message): array
    {
        return [...$message->only([
            'id', 'message', 'admin_reply', 'replied_at', 'created_at', 'is_read', 'status',
            'diagnostic_status',
        ]), 'has_screenshot' => (bool) $message->screenshot_path,
            'screenshot_url' => $message->screenshot_path ? '/chat/'.$message->id.'/screenshot' : null];
    }

    public function screenshot($id, SupportScreenshotService $screenshots)
    {
        $message = ChatMessage::findOrFail($id);
        abort_unless((auth('admin')->check() || $this->owns($message)) && $message->screenshot_path, 404);
        $path = $screenshots->absolutePath($message->screenshot_path);
        $mime = match (pathinfo($path, PATHINFO_EXTENSION)) {
            'jpg' => 'image/jpeg', 'webp' => 'image/webp', default => 'image/png'
        };

        return response()->file($path, [
            'Content-Type' => $mime, 'Cache-Control' => 'private, no-store, max-age=0', 'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private function owns(ChatMessage $message): bool
    {
        return auth()->check() ? $message->user_id === auth()->id()
            : (auth('company')->check() ? $message->company_id === auth('company')->id()
                : $message->session_id !== null && $message->session_id === session()->getId());
    }
}
