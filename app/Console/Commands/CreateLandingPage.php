<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\LandingPage;
use App\Rules\SafeWebhookUrl;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('lp:create {client : Client ID}
    {name : Landing page name}
    {--url= : Landing page URL}
    {--map=* : Field mapping as form_field=our_field, e.g. --map=your_mobile=phone}
    {--pabbly= : Pabbly webhook URL for this page only (otherwise the client\'s is used)}
    {--list= : EngageFlow list name to pass to Pabbly}
    {--tag= : EngageFlow tag to pass to Pabbly}')]
#[Description('Add a landing page to a client and print its webhook URL')]
class CreateLandingPage extends Command
{
    private const TARGETS = ['name', 'email', 'phone', 'first_name', 'last_name'];

    public function handle(): int
    {
        $client = Client::find($this->argument('client'));

        if (! $client) {
            $this->error('No client with that ID.');

            return self::FAILURE;
        }

        $name = trim((string) $this->argument('name'));
        $url = trim((string) $this->option('url')) ?: null;
        $pabbly = $this->option('pabbly') ?: null;

        $validator = Validator::make(['name' => $name, 'url' => $url, 'pabbly' => $pabbly], [
            'name' => ['required', 'max:255'],
            'url' => ['nullable', 'url:http,https', 'max:2048'],
            'pabbly' => ['bail', 'nullable', 'max:2000', 'url:https', new SafeWebhookUrl],
        ], [
            'name.required' => 'The landing page name can\'t be empty.',
            'name.max' => 'The landing page name is longer than 255 characters.',
            'url.url' => 'The --url value is not a valid http:// or https:// address.',
            'url.max' => 'The --url value is longer than 2048 characters.',
            'pabbly.url' => 'The --pabbly value is not a valid https:// URL.',
            'pabbly.max' => 'The --pabbly value is longer than 2000 characters.',
        ]);

        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        // One page per address and client (the same comparison the database uses).
        $urlKey = LandingPage::urlKey($url);
        $existing = $urlKey ? $client->landingPages()->where('url_key', $urlKey)->first() : null;

        if ($existing) {
            $this->error("This client already has a landing page with that address: \"{$existing->name}\" (ID {$existing->id}).");

            return self::FAILURE;
        }

        $mapping = [];

        foreach ($this->option('map') as $pair) {
            [$source, $target] = array_pad(explode('=', $pair, 2), 2, null);

            if (! $source || ! in_array($target, self::TARGETS, true)) {
                $this->error("Bad --map value \"{$pair}\". Use form_field=".implode('|', self::TARGETS));

                return self::FAILURE;
            }

            $mapping[$source] = $target;
        }

        $page = LandingPage::create([
            'client_id' => $client->id,
            'name' => $name,
            'url' => $url,
            'field_mapping' => $mapping ?: null,
            'pabbly_webhook_url' => $pabbly,
            'list' => $this->option('list'),
            'tag' => $this->option('tag'),
        ]);

        $this->info("Landing page \"{$page->name}\" added to {$client->name} (ID {$page->id}).");
        $this->line('Point the form\'s webhook (POST) to:');
        $this->line(route('webhooks.lp', $page->lp_key));

        return self::SUCCESS;
    }
}
