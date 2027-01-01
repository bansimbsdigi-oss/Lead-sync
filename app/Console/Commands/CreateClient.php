<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Rules\SafeWebhookUrl;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

#[Signature('client:create {name : Client name}
    {--pabbly= : Pabbly webhook URL for this client}
    {--notify-to= : Email address for this client\'s failure alerts}
    {--engageflow-secret= : Shared secret EngageFlow sends with its webhooks (generated if left out)}
    {--no-secret : Do not use a secret for this client\'s EngageFlow webhook}')]
#[Description('Add a client (until the admin panel exists)')]
class CreateClient extends Command
{
    public function handle(): int
    {
        $name = trim((string) $this->argument('name'));
        $pabbly = $this->option('pabbly') ?: null;
        $notifyTo = $this->option('notify-to') ?: null;

        $validator = Validator::make(['name' => $name, 'pabbly' => $pabbly, 'notify-to' => $notifyTo], [
            'name' => ['required', 'max:255'],
            'pabbly' => ['bail', 'nullable', 'max:2000', 'url:https', new SafeWebhookUrl],
            'notify-to' => ['nullable', 'email', 'max:255'],
        ], [
            'name.required' => 'The client name can\'t be empty.',
            'name.max' => 'The client name is longer than 255 characters.',
            'pabbly.url' => 'The --pabbly value is not a valid https:// URL.',
            'pabbly.max' => 'The --pabbly value is longer than 2000 characters.',
            'notify-to.email' => 'The --notify-to value is not a valid email address.',
            'notify-to.max' => 'The --notify-to value is longer than 255 characters.',
        ]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $secret = $this->option('no-secret') ? null : ($this->option('engageflow-secret') ?: Str::random(48));

        $client = Client::create([
            'name' => $name,
            'engageflow_webhook_secret' => $secret,
            'pabbly_webhook_url' => $pabbly,
            'notify_channel' => $notifyTo ? 'mail' : null,
            'notify_to' => $notifyTo,
        ]);

        $this->info("Client \"{$client->name}\" created (ID {$client->id}).");

        if ($client->hold_sends) {
            $this->warn('No Pabbly webhook URL was given, so its sends are on hold: leads are collected and wait.');
            $this->warn('Add the URL in the admin panel (or to a landing page) and the hold is released.');
        }

        $this->newLine();
        $this->line('Landing page webhook URL (one for all this client\'s pages; send the page address as page_url):');
        $this->line(route('webhooks.client-lp', $client->lp_webhook_key));
        $this->newLine();
        $this->line('EngageFlow webhook URL (set it in this client\'s EngageFlow):');
        $this->line(route('webhooks.engageflow', $client->client_key));

        if ($secret) {
            $this->line('EngageFlow must send this secret in the "'.config('leadsync.engageflow.secret_header')
                .'" header, or sign the body with it (HMAC-SHA256 in "'.config('leadsync.engageflow.signature_header').'"):');
            $this->line($secret);
        }

        $this->newLine();
        $this->line("Add a landing page with: php artisan lp:create {$client->id} \"Page name\"");

        return self::SUCCESS;
    }
}
