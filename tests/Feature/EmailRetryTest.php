<?php

use App\Models\NewsletterSubscriber;
use App\Notifications\Concerns\RetriesWithDelay;
use App\Notifications\NewsletterConfirmationNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

arch('every queued email waits between retries')
    ->expect('App\Notifications')
    ->classes()
    ->toUseTrait(RetriesWithDelay::class)
    ->ignoring('App\Notifications\Concerns');

it('waits before retrying an email the provider refused, instead of giving up at once', function () {
    $this->freezeSecond();
    Mail::extend('refusing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('550 Too many emails per second');
        }

        public function __toString(): string
        {
            return 'refusing://';
        }
    });
    config(['mail.default' => 'refusing', 'mail.mailers.refusing' => ['transport' => 'refusing'], 'queue.default' => 'database']);
    $subscriber = NewsletterSubscriber::create(['email' => 'ada@example.com', 'token' => str_repeat('a', 40), 'consented_at' => now(), 'consent_text' => 'Yes']);
    $subscriber->notify(new NewsletterConfirmationNotification($subscriber));

    $this->artisan('queue:work', ['--once' => true, '--tries' => 1]);

    expect(DB::table('jobs')->value('available_at'))->toBe(now()->addSeconds(10)->timestamp)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});
