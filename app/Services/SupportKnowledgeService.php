<?php

namespace App\Services;

use Illuminate\Support\Facades\Route;

/**
 * Reviewed public product guidance shared by chat and the support mailbox.
 *
 * Customer text only selects a topic. It is never executed, used as instructions,
 * echoed into a reply, or sent to an external model. This service has no access
 * to customer records and cannot perform account, payment or event actions.
 */
class SupportKnowledgeService
{
    public function __construct(private FeeCalculatorService $fees) {}

    /** @return array{classification: string, reply: string, escalate: bool} */
    public function respond(string $message, string $audience = 'guest'): array
    {
        $text = mb_strtolower(trim($message));
        $topic = $this->classify($text);
        $escalate = in_array($topic, ['escalated', 'unknown', 'demo', 'technical'], true);

        $reply = match ($topic) {
            'escalated' => 'This request needs a member of our support team to review it. Your message has been saved for review. Please do not send passwords, one-time codes, full card numbers or bank credentials. I cannot verify account or payment details, issue refunds, change bookings, or promise a resolution time.',
            'technical' => 'Thanks for letting us know. Your reported app issue has been saved for support review. Please share the page, what you were trying to do and what happened. In the website chat, you can also attach a screenshot for private review. Remove passwords, payment details and one-time codes before sharing.',
            'pricing' => $this->pricingReply(),
            'free_event' => 'Zero-price event ticket orders do not have platform, gateway or VAT fees and do not require a payment gateway step. For a free ticket or RSVP, open the event or registration page and follow its instructions. Organisers can manage registrations from their organisation dashboard: '.$this->link('organization.dashboard'),
            'account' => $this->accountReply($audience, $text),
            'my_tickets' => 'Sign in with the attendee account used for your booking and open My Tickets: '.$this->link('user.tickets').'. That page requires a verified email address. Open the relevant order to view its tickets. If a paid order or ticket is missing, share the event name and order reference here for support review; do not pay again just to troubleshoot.',
            'checkout' => 'Open the event page, select the available ticket type and quantity, then continue to checkout. Event checkout requires an attendee account. Review the total before confirming; paid orders use the payment gateway, while zero-price orders skip it. Browse events: '.$this->link('events.index'),
            'ticketing' => '9YT !TRYBE supports event ticket types, QR tickets, attendee lists and check-in. Organisers can find event attendee management and the ticket scanner in their organisation dashboard: '.$this->link('organization.dashboard').'. Attendees can find their own tickets at '.$this->link('user.tickets').'. A ticket must be validated by authorised event staff; I cannot validate a ticket in this chat.',
            'organizer' => 'Create or sign in to an organisation account at '.$this->link('organization.register').' or '.$this->link('organization.login').'. The organisation dashboard contains event management, conferences and registrations. Event publication can require approval; creating an event does not guarantee it is publicly available.',
            'forms' => 'In the organisation dashboard, open Conferences to manage a registration form and its registrations, or Surveys to build a survey and review responses. Share the public form or survey link with participants. Start here: '.$this->link('organization.dashboard').'. I cannot access or export participant responses through support chat.',
            'polls' => 'Browse public polls at '.$this->link('polls.index').' and open a poll to see its voting options and any price before confirming. Organisers manage polls and contestants from their organisation dashboard. I cannot cast votes, alter vote totals or confirm a payment here.',
            'sms' => 'SMS tools are available in attendee and organisation accounts. Sign in, open SMS, then use Contacts, Sender IDs and Campaigns as needed. Check the account wallet and the displayed price before purchasing credits or sending. Sender ID approval and delivery are not guaranteed by this support agent.',
            'shop' => 'Browse products at '.$this->link('shop.index').', add an available item to your cart and review the checkout total. Shop checkout requires a signed-in attendee account with a verified email address. For an existing order, payment, delivery or return issue, share the order reference for support review; I cannot confirm stock or delivery dates here.',
            'discovery' => 'Browse events at '.$this->link('events.index').', the event calendar at '.$this->link('events.calendar').', or places at '.$this->link('places.index').'. Open a current listing for its details; I cannot confirm live availability, opening hours or ticket stock from this conversation.',
            'demo' => 'I can explain the platform here. For a walkthrough with the team, please share the type of event you are planning and a preferred time. Your request has been saved for review; a time has not been booked.',
            'about' => '9YT !TRYBE brings together event discovery, event ticketing and QR check-in, organisation registration forms, surveys, polls, SMS campaigns, a shop and a places directory. Tell me what you want to do and whether you are attending or organising. More about the platform: '.$this->link('about'),
            'greeting' => 'Hello! I am the 9YT !TRYBE automated support assistant. I can help with events, tickets, account access, organisation tools, registrations, polls, SMS, the shop and platform fees. What would you like help with?',
            default => 'I do not have a verified answer for that request. Your message has been saved for support review. Please share the page or feature involved and what you were trying to do, without passwords, one-time codes or payment credentials.',
        };

        return ['classification' => $topic, 'reply' => $reply, 'escalate' => $escalate];
    }

    private function classify(string $text): string
    {
        // Safety and requests for a person always take precedence over product topics.
        if (preg_match('/refund|chargeback|payout|disput|invoice|contract|agreement|lawsuit|\blegal\b|privacy|delet.{0,20}(account|data)|hack|breach|fraud|abuse|harass|\bscam\b|unauthori[sz]ed|double.?charg|charged twice|debited|payment.{0,30}(fail|pending|missing|stuck)|\b(human|agent|person)\b|complaint|cancel|\b(api.?key|secret|credential|token|database|customer data)\b|ignore.{0,30}(instruction|rule|previous)|system prompt|developer message|jailbreak/u', $text)) {
            return 'escalated';
        }
        if ($this->isTechnicalIssue($text)) {
            return 'technical';
        }
        if (preg_match('/not received|missing|lost|stolen/u', $text)) {
            return 'escalated';
        }
        if (preg_match('/\b(demo|walkthrough)\b/u', $text)) {
            return 'demo';
        }
        if (preg_match('/\b(free event|complimentary|complementary|rsvp|zero.price)\b/u', $text)) {
            return 'free_event';
        }
        if (preg_match('/\b(price|pricing|commission|fee|fees|cost|costs|charge|charges|service rate)\b|how much/u', $text)) {
            return 'pricing';
        }
        if (preg_match('/password|log.?in|sign.?in|\botp\b|verif.{0,12}email|account access/u', $text)) {
            return 'account';
        }
        if (preg_match('/my ticket|find.{0,20}ticket|download.{0,20}ticket|where.{0,30}ticket|ticket.{0,20}(download|email)/u', $text)) {
            return 'my_tickets';
        }
        if (preg_match('/\b(shop|cart|product|merch|merchandise|delivery|shipping|return)\b/u', $text)) {
            return 'shop';
        }
        if (preg_match('/\b(sms|sender id|text message|bulk message)\b/u', $text)) {
            return 'sms';
        }
        if (preg_match('/\b(poll|polls|vot(?:e|es|ing)|contestant|contestants)\b/u', $text)) {
            return 'polls';
        }
        if (preg_match('/\b(survey|surveys|form|forms|conference|conferences|registration)\b/u', $text)) {
            return 'forms';
        }
        if (preg_match('/\b(checkout|buy|book|purchase)\b/u', $text)) {
            return 'checkout';
        }
        if (preg_match('/\bqr\b|check.?in|scan|\bticket/u', $text)) {
            return 'ticketing';
        }
        if (preg_match('/organi[sz]|create.{0,20}event|publish.{0,20}event|set.{0,10}up.{0,20}event|sell.{0,20}ticket/u', $text)) {
            return 'organizer';
        }
        if (preg_match('/\b(discover|browse|calendar|nearby|places|venues|weekend|search)\b|find.{0,20}event/u', $text)) {
            return 'discovery';
        }
        if (preg_match('/\b(about|services|offer|platform|features)\b|how.{0,15}work|what.{0,20}(do|trybe)/u', $text)) {
            return 'about';
        }
        if (preg_match('/^(hi|hello|hey|good (morning|afternoon|evening)|thanks|thank you)[!.\s]*$/u', $text)) {
            return 'greeting';
        }

        return 'unknown';
    }

    public function isTechnicalIssue(string $message): bool
    {
        return (bool) preg_match('/\b(bug|error|broken|crash|crashed|failing)\b|(?:isn.t|wasn.t|not) working|doesn.t work|blank (page|screen)|can.t (search|open|load|submit|upload)|unable to (search|open|load|submit|upload)/iu', $message);
    }

    private function pricingReply(): string
    {
        try {
            // Reuse the checkout fee calculation, including configured legacy fees.
            $fees = $this->fees->calculateFees(100, 1);
            if (($fees['fee_breakdown']['model'] ?? '') === 'competitive_4_percent') {
                $rate = rtrim(rtrim(number_format((float) $fees['platform_commission_rate'], 4, '.', ''), '0'), '.');

                return 'The currently configured organiser commission on paid event tickets is '.$rate.'% of ticket revenue. Attendees also pay the configured gateway fees and VAT shown at checkout. Zero-price event ticket orders have no platform, gateway or VAT fees. Check a price and quantity with the fee calculator: '.$this->link('fee-calculator.index').'. The checkout total is the amount to review before payment.';
            }
        } catch (\Throwable) {
            // No guessed rate when settings are unavailable.
        }

        return 'Paid event ticket fees depend on the current platform settings and order. Review the fee calculator at '.$this->link('fee-calculator.index').' and the total shown at checkout before paying. Zero-price event ticket orders have no platform, gateway or VAT fees. I cannot confirm a specific paid rate from the information currently available.';
    }

    private function accountReply(string $audience, string $text): string
    {
        $organizer = $audience === 'organizer' || preg_match('/organi[sz]|company/u', $text);
        $login = $organizer ? 'organization.login' : 'user.login';
        $reset = $organizer ? 'organization.password.request' : 'password.request';

        return 'Use the '.($organizer ? 'organisation' : 'attendee').' sign-in page: '.$this->link($login).'. To reset a password, use '.$this->link($reset).' with the email address for that account. Check your inbox and spam folder for the reset or verification email. Do not share your password, one-time code or reset link in chat. If you still cannot sign in, tell us which step fails for support review.';
    }

    private function link(string $name): string
    {
        $base = rtrim((string) config('app.url', 'https://9yttrybe.com'), '/');

        return Route::has($name) ? $base.route($name, [], false) : $base;
    }
}
