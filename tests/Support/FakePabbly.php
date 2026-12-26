<?php

namespace Tests\Support;

use App\Models\Client;
use Closure;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * A stand-in for Pabbly Connect plus the EngageFlow step behind it.
 *
 * Each client gets its own fake workflow URL. When a lead is sent there, the
 * fake answers like Pabbly and (if the workflow and EngageFlow's webhook are
 * on) queues EngageFlow's webhook back to us after a delay, the way a real
 * workflow with a delay step would. The test's clock decides when it arrives.
 */
class FakePabbly
{
    /** Answer to give: an HTTP status, or 'timeout' for a connection error. */
    public int|string $answer = 200;

    /** Answers for the next calls, used before $answer (e.g. [500, 200]). */
    public array $nextAnswers = [];

    /** Workflow switched on in Pabbly (if off, Pabbly still answers 200). */
    public bool $workflowOn = true;

    /** EngageFlow's outgoing webhook to us is switched on. */
    public bool $engageflowWebhookOn = true;

    /** Minutes between Pabbly taking the lead and EngageFlow's webhook. */
    public int $delayMinutes = 1;

    /** The workflow saves our lead_id into an EngageFlow field. */
    public bool $savesLeadRef = true;

    /** @var array<int, array{url: string, payload: array}> everything Pabbly received */
    public array $received = [];

    /** @var array<int, array{due: Carbon, client: Client, body: array}> */
    private array $outbox = [];

    /** @var array<string, Client> */
    private array $clients = [];

    private int $engageflowIds = 0;

    /** @param Closure(Client, array): mixed $deliver posts EngageFlow's webhook to our app */
    public function __construct(private Closure $deliver)
    {
        Http::fake(['https://pabbly.test/*' => fn (Request $request) => $this->receive($request)]);
    }

    /** A workflow URL for this client (also used for a landing page override). */
    public function urlFor(Client $client, string $suffix = ''): string
    {
        $url = 'https://pabbly.test/'.$client->client_key.$suffix;
        $this->clients[$url] = $client;

        return $url;
    }

    /** Delivers every EngageFlow webhook that is due by now. */
    public function deliverDue(): void
    {
        foreach ($this->outbox as $i => $item) {
            if ($item['due']->lte(now())) {
                unset($this->outbox[$i]);
                ($this->deliver)($item['client'], $item['body']);
            }
        }
    }

    public function waiting(): int
    {
        return count($this->outbox);
    }

    /** @return array<int, array> payloads sent to one URL */
    public function receivedAt(string $url): array
    {
        return array_values(array_map(fn ($r) => $r['payload'], array_filter($this->received, fn ($r) => $r['url'] === $url)));
    }

    private function receive(Request $request)
    {
        $answer = $this->nextAnswers ? array_shift($this->nextAnswers) : $this->answer;

        if ($answer === 'timeout') {
            return Http::failedConnection('cURL error 28: Operation timed out')($request);
        }

        $this->received[] = ['url' => $request->url(), 'payload' => $request->data()];

        if ($answer >= 200 && $answer < 300 && $this->workflowOn && $this->engageflowWebhookOn && isset($this->clients[$request->url()])) {
            $lead = $request->data();
            $this->outbox[] = [
                'due' => now()->addMinutes($this->delayMinutes),
                'client' => $this->clients[$request->url()],
                'body' => array_filter([
                    'event' => 'lead.created',
                    'id' => 'ef_'.(++$this->engageflowIds),
                    'name' => $lead['name'] ?? null,
                    'email' => $lead['email'] ?? null,
                    'phone' => $lead['phone'] ?? null,
                    'lead_ref' => $this->savesLeadRef ? $lead['lead_id'] : null,
                ]),
            ];
        }

        return Http::response($answer < 300 ? '{"status":"success"}' : 'Error', $answer);
    }
}
