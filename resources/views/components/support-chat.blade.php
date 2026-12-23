@once
<link rel="stylesheet" href="{{ asset('css/support-chat.css') }}?v={{ filemtime(public_path('css/support-chat.css')) }}">
<div class="trybe-support" data-support-chat data-authenticated="{{ auth()->check() || auth('company')->check() ? 'true' : 'false' }}">
    <button class="trybe-support-launcher" type="button" data-chat-open aria-label="Chat with !Trybe" aria-controls="trybe-support-panel" aria-expanded="false">
        <svg viewBox="0 0 24 24" width="23" height="23" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M20 11.5a8.4 8.4 0 0 1-8.5 8.2 10 10 0 0 1-3.6-.7L3 21l1.8-4.8a8.1 8.1 0 0 1-1.3-4.4A8.4 8.4 0 0 1 12 3.5a8.3 8.3 0 0 1 8 8Z"/><path d="M8 11.5h.01m4 0h.01m4 0h.01"/></svg>
        <span>Ask !Trybe</span>
    </button>
    <section id="trybe-support-panel" class="trybe-support-panel" role="dialog" aria-modal="false" aria-labelledby="trybe-support-title" dir="ltr" hidden>
        <header class="trybe-support-header">
            <div class="trybe-support-identity"><span class="trybe-support-avatar" aria-hidden="true">!</span><div><h2 id="trybe-support-title">Ask !Trybe</h2><p>Here to help you find your way</p></div></div>
            <div class="trybe-support-header-actions"><button type="button" data-chat-refresh aria-label="Refresh conversation" title="Refresh conversation">@include('components.support-chat-icon', ['icon' => 'refresh'])</button><button type="button" data-chat-close aria-label="Close chat" title="Close chat">@include('components.support-chat-icon', ['icon' => 'close'])</button></div>
        </header>
        <div class="trybe-support-messages" data-chat-messages role="log" aria-live="polite" aria-relevant="additions text" aria-label="Support conversation">
            <div class="trybe-support-welcome" data-chat-welcome>
                <p class="trybe-support-message-label">!Trybe</p>
                <p class="trybe-support-message-body">Hey! What can I help you with today? Ask me about events, tickets, places, or anything on your mind.</p>
                <div class="trybe-support-prompts" aria-label="Suggested questions">
                    <button type="button" data-chat-prompt="What events are happening near me tonight?">What's on tonight?</button>
                    <button type="button" data-chat-prompt="Help me find free events.">Find free events</button>
                    <button type="button" data-chat-prompt="How do tickets work on 9YT !TRYBE?">How do tickets work?</button>
                </div>
            </div>
        </div>
        <p class="trybe-support-status" data-chat-status role="status" aria-live="polite"></p>
        <form class="trybe-support-form" data-chat-form enctype="multipart/form-data">
            <fieldset class="trybe-support-contact" data-chat-contact hidden>
                <legend>Want a personal follow-up? Leave your details here.</legend>
                <label><span>Name</span><input name="name" autocomplete="name" maxlength="255" placeholder="Your name"></label>
                <label><span>Email</span><input name="email" type="email" autocomplete="email" maxlength="255" placeholder="Email for replies"></label>
            </fieldset>
            <label class="trybe-support-label" for="trybe-support-message">Message !Trybe</label>
            <div class="trybe-support-compose"><textarea id="trybe-support-message" name="message" maxlength="1000" rows="2" placeholder="Ask me anything…"></textarea><button type="submit" data-chat-send aria-label="Send message">Send</button></div>
            <div class="trybe-support-attachment"><label class="trybe-support-file"><input name="screenshot" type="file" accept="image/png,image/jpeg,image/webp" data-chat-file>@include('components.support-chat-icon', ['icon' => 'plus'])<span>Add screenshot</span></label><span data-chat-filename>PNG, JPG or WebP · 3 MB max</span><button type="button" data-chat-remove hidden aria-label="Remove selected screenshot">@include('components.support-chat-icon', ['icon' => 'close'])</button></div>
            <details class="trybe-support-privacy"><summary>Privacy &amp; screenshots</summary><p>AI helps with replies. Screenshots go to our support team. Please remove passwords, payment details and one-time codes before sending.</p></details>
        </form>
        <footer class="trybe-support-footer"><span>Need a person?</span><a href="{{ route('contact') }}">Contact the team @include('components.support-chat-icon')</a></footer>
    </section>
</div>
<script src="{{ asset('js/support-chat.js') }}?v={{ filemtime(public_path('js/support-chat.js')) }}" defer></script>
@endonce
