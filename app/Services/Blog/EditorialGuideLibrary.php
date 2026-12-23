<?php

namespace App\Services\Blog;

use Illuminate\Support\Str;

final class EditorialGuideLibrary
{
    public function generate(string $topic): ?array
    {
        $guides = [
            'How to sell more event tickets' => [
                'Make the event easy to understand' => 'Give guests the essential facts before asking them to book: the event name, date, venue, experience and ticket options. Use the original flyer alongside readable event details. A flyer can establish the mood, while text helps people compare options and search for the event.',
                'Explain each ticket option' => 'Use clear names and descriptions for entry options. Check available quantities, sales dates and purchase limits before publishing. Explain what is included and any entry restrictions. Keep the advertised price consistent with the booking details and show guests the total before payment.',
                'Share a direct booking destination' => 'Share the public event page rather than requiring guests to search for it again. It brings the flyer, details and booking action together. Test the link on a phone and check that the date, location and ticket availability are accurate.',
                'Learn from real activity' => 'Review the event analytics and attendee list in your organizer account. Use actual booking activity to decide whether the event description, distribution or ticket options need attention. There is no guaranteed sales result: clear information and a reliable booking experience give interested guests a better chance to act.',
            ],
            'How to promote your event with bulk SMS' => [
                'Start with an appropriate audience' => 'Use contacts who expect to hear from your organization. Keep contact groups relevant to the event and do not treat a phone-number list as permission to send every promotion. Check the audience before creating a campaign.',
                'Write a message people can act on' => 'Put the event name, date and a useful reason to attend near the beginning. Include a direct event link or a clear next step. Keep the wording short enough for the channel. If the AI drafting assistant is unavailable, you can write and edit the message yourself.',
                'Review the campaign before sending' => 'Check the sender ID, recipients, spelling, dates and link. Review the wallet balance and campaign cost before confirming a paid action. A scheduled message needs an accurate send time; a draft should remain a draft until the details are ready.',
                'Check delivery separately from attendance' => 'Delivery reports show what happened to messages; they do not establish that recipients booked or attended. Compare campaign activity with event bookings to judge whether the promotion helped. Avoid repeated messages to people who no longer want updates.',
            ],
            'How to create a high-converting event page' => [
                'Lead with the experience' => 'Explain what the guest can expect in plain language. A clear summary helps someone decide whether a concert, party, workshop or other experience suits them. Do not add performers, benefits or promises that have not been confirmed.',
                'Keep the practical details together' => 'Provide the date, time, venue, address and any age or entry restrictions. For an online event, explain the platform and access arrangements. Check the map destination before publishing so guests can plan their journey.',
                'Respect the flyer and the phone screen' => 'Upload readable artwork and keep its original colours. Put essential details in the event description as well, since image text may be hard to read on a phone. Test the page at phone width and make sure the booking control and ticket descriptions are easy to use.',
                'Make the next step clear' => 'Explain ticket choices and available quantities, then let the guest continue to booking. If an option is sold out, state that clearly. Recheck the published page when event details change. Good page design supports clarity; it cannot guarantee a conversion rate.',
            ],
            'How to use polls to boost engagement' => [
                'Ask one clear question' => 'Choose a question that fits the event or community. Keep the wording neutral and the answer options easy to distinguish. A useful poll gives people a reason to participate without needing a long explanation.',
                'Set expectations before voting' => 'Explain the voting period, eligibility and how the result will be used. If voting has a price or limit, make it visible before someone participates. Do not present a promotional poll as a scientific survey of an entire population.',
                'Connect the poll to the experience' => 'A poll can help a community choose a theme, share a preference or participate in an event activity. Link participants to relevant event information so the vote has context. Use a direct public poll link when sharing it.',
                'Report results accurately' => 'Review the recorded results and describe them as the votes received through that poll. Avoid claims that extend beyond the participating audience. If the poll informs an event decision, explain the outcome and what happens next.',
            ],
            'How to create surveys that get responses' => [
                'Decide what you need to learn' => 'Start with a specific purpose, such as understanding the attendee experience or improving a future event. Collect only information useful to that purpose. Explain why you are asking and keep the survey short enough to complete comfortably on a phone.',
                'Use the right question type' => 'Choose short text for concise answers, choice questions for comparable preferences and a scale when you need a consistent rating. Keep options distinct. Mark a question required only when the answer is necessary.',
                'Preview the complete form' => 'Use the survey preview before sharing its public link. Read every question, try each input type and check the order on a phone. Explain any unfamiliar terms. If you collect contact details, make their intended use clear.',
                'Turn feedback into a practical change' => 'Review responses for patterns and specific issues. Separate a small set of responses from a claim about every attendee. Choose changes you can carry out, and let the community know how its feedback informed the next event.',
            ],
        ];
        if (!isset($guides[$topic])) return null;
        $content = collect($guides[$topic])->map(fn ($text, $heading) => $heading . "\n\n" . $text)->implode("\n\n");
        $content .= "\n\nExplore events and current booking details\n" . route('events.index') . "\n\nCreate and manage your event\n" . route('organization.login');
        $summary = 'Practical steps for organizers using 9YT !TRYBE°, with clear information, mobile-friendly experiences and accurate expectations.';
        return ['title'=>$topic,'summary'=>$summary,'content'=>$content,'meta_title'=>Str::limit($topic . ' | 9YT !TRYBE', 60, ''),'meta_description'=>Str::limit($summary,155,''),'category'=>'organizer-guides','author'=>'9YT !TRYBE°'];
    }
}
