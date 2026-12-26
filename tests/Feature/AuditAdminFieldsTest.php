<?php

namespace Tests\Feature;

use App\Filament\Resources\LeadFields\Pages\ListLeadFields;
use App\Filament\Widgets\SystemHealthOverview;
use App\Jobs\MergeLeadField;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadField;
use App\Models\User;
use App\Services\SystemHealth;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Audit findings around lead fields (merge, limits, delete) and the queue messages. */
class AuditAdminFieldsTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    protected function setUp(): void
    {
        parent::setUp();
        config(['leadsync.grace_minutes' => 5]);
        $this->client = Client::factory()->create();
        $this->page = LandingPage::factory()->for($this->client)->create();
        $this->actingAs(User::factory()->create());
    }

    private function submit(array $data, ?LandingPage $page = null): void
    {
        $this->postJson('/api/webhooks/lp/'.($page ?? $this->page)->lp_key, $data)->assertOk();
    }

    private function addField(string $key, string $label): LeadField
    {
        return LeadField::create(['key' => $key, 'match_key' => str_replace('_', '', $key), 'label' => $label]);
    }

    private function lead(array $fields): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'fields' => $fields]);
    }

    // A6

    #[Test]
    public function the_merge_pop_up_states_all_effects_and_counts_the_leads_with_both(): void
    {
        $town = $this->addField('town', 'Town');
        $city = $this->addField('city', 'City');
        $this->lead(['town' => 'Agra', 'city' => 'Delhi']);
        $this->lead(['town' => 'Pune']);

        Livewire::test(ListLeadFields::class)
            ->mountAction(TestAction::make('merge')->table($town))
            ->fillForm(['target_id' => $city->id])
            ->assertMountedActionModalSee([
                '1 lead(s) have a value in both',
                'stays on the lead under its old name',
                'Pabbly then receives this field as',
                'This cannot be undone.',
            ]);
    }

    // A7

    #[Test]
    public function a_merge_is_queued_and_shown_as_running_until_the_job_is_done(): void
    {
        Queue::fake();
        $town = $this->addField('town', 'Town');
        $city = $this->addField('city', 'City');
        $lead = $this->lead(['town' => 'Pune']);

        $town->mergeInto($city);

        Queue::assertPushed(MergeLeadField::class, 1);
        $this->assertTrue($town->fresh()->merging);
        $this->assertSame(['town' => 'Pune'], $lead->fresh()->fields);
        $this->assertSame('city', LeadField::keyFor('Town')); // new sign-ups already go to the target
        $this->assertTrue(Cache::lock('lead-fields:merge', 1)->get()); // not held while the job waits

        Livewire::test(ListLeadFields::class)
            ->assertTableColumnStateSet('used_as', 'Merging… (into City)', $town)
            ->assertActionHidden(TestAction::make('merge')->table($town))
            ->assertActionVisible(TestAction::make('resumeMerge')->table($town))
            ->assertActionHidden(TestAction::make('deleteField')->table($town));
    }

    #[Test]
    public function no_second_merge_starts_while_one_is_running(): void
    {
        Queue::fake();
        $town = $this->addField('town', 'Town');
        $city = $this->addField('city', 'City');
        $town->mergeInto($city);

        $this->expectException(InvalidArgumentException::class);
        $city->mergeInto($this->addField('place', 'Place'));
    }

    #[Test]
    public function the_job_works_in_small_runs_that_queue_the_rest_and_can_run_twice(): void
    {
        Queue::fake();
        $town = $this->addField('town', 'Town');
        $city = $this->addField('city', 'City');
        $leads = collect(range(1, 3))->map(fn (int $i) => $this->lead(['town' => "t{$i}"]));
        $leads[0]->sources()->create(['landing_page_id' => $this->page->id, 'submitted_at' => now(), 'fields' => ['town' => 's']]);
        $town->mergeInto($city);

        $first = new MergeLeadField($town->id, chunk: 1, chunksPerRun: 2);
        $first->handle();
        $first->handle(); // delivered twice

        $this->assertSame([['city' => 't1'], ['city' => 't2'], ['town' => 't3']], Lead::orderBy('id')->get()->pluck('fields')->all());
        $this->assertTrue($town->fresh()->merging);

        $ran = [];

        for ($i = 0; $i < 20 && $town->fresh()->merging; $i++) {
            $next = Queue::pushed(MergeLeadField::class, fn (MergeLeadField $job) => ! in_array($job, $ran, true))->last();
            $ran[] = $next;
            $next->handle();
        }

        $this->assertFalse($town->fresh()->merging);
        $this->assertSame(['city' => 't3'], $leads[2]->fresh()->fields);
        $this->assertSame(['city' => 's'], $leads[0]->sources()->sole()->fields);
    }

    // A8

    #[Test]
    public function one_client_can_list_only_so_many_new_fields_a_day_and_keeps_every_value(): void
    {
        config(['leadsync.new_lead_fields_per_day' => 2]);
        $before = LeadField::count();

        $this->submit(['email' => 'a@x.com', 'one' => '1', 'two' => '2', 'threeThings' => '3']);

        $this->assertSame($before + 2, LeadField::count());
        $this->assertEquals(['one' => '1', 'two' => '2', 'three_things' => '3'], Lead::sole()->fields);

        // Another client has its own allowance; tomorrow this one has a new one.
        $this->submit(['email' => 'b@x.com', 'four' => '4'], LandingPage::factory()->create());
        $this->assertDatabaseHas('lead_fields', ['key' => 'four']);
        $this->travel(1)->days();
        $this->submit(['email' => 'c@x.com', 'five' => '5']);
        $this->assertDatabaseHas('lead_fields', ['key' => 'five']);
    }

    // L12

    #[Test]
    public function a_value_saved_under_the_old_squashed_key_is_not_doubled(): void
    {
        $this->submit(['email' => 'a@x.com']);
        Lead::sole()->update(['fields' => ['budgetrange' => 'low']]);
        $this->travel(10)->minutes();

        $this->submit(['email' => 'a@x.com', 'Budget Range' => 'high']);

        $this->assertEquals(['budget_range' => 'high'], Lead::sole()->fields);
    }

    #[Test]
    public function fields_can_be_deleted_from_the_list_but_the_values_stay(): void
    {
        $city = $this->addField('city', 'City');
        $lead = $this->lead(['city' => 'Pune']);

        Livewire::test(ListLeadFields::class)->callAction(TestAction::make('deleteField')->table($city));

        $this->assertModelMissing($city);
        $this->assertSame(['city' => 'Pune'], $lead->fresh()->fields);
    }

    #[Test]
    public function built_in_and_merged_fields_are_kept_on_the_list(): void
    {
        $town = $this->addField('town', 'Town');
        $city = $this->addField('city', 'City');
        $spare = $this->addField('spare', 'Spare');
        $town->mergeInto($city);
        $default = LeadField::where('key', 'utm_source')->sole();

        $component = Livewire::test(ListLeadFields::class)->set('tableRecordsPerPage', 50);

        foreach ([$town, $city, $default] as $field) {
            $component->assertActionHidden(TestAction::make('deleteField')->table($field));
        }

        $component->selectTableRecords([$town, $city, $default, $spare])
            ->callAction(TestAction::make('deleteField')->table()->bulk());

        $this->assertModelExists($town);
        $this->assertModelExists($city);
        $this->assertModelExists($default);
        $this->assertModelMissing($spare);
    }

    #[Test]
    public function the_page_warns_when_the_list_is_nearly_full_or_full(): void
    {
        $count = LeadField::count();

        config(['leadsync.max_lead_fields' => 100]);
        $this->get('/admin/lead-fields')->assertOk()->assertDontSee('the list is');

        config(['leadsync.max_lead_fields' => $count + 1]);
        $this->addField('city', 'City');
        $this->get('/admin/lead-fields')->assertSee('the list is full');
    }

    // A14

    #[Test]
    public function crashing_jobs_are_not_called_a_stuck_queue(): void
    {
        config(['queue.default' => 'database', 'leadsync.failed_jobs_alarm' => 1]);
        DB::table('failed_jobs')->insert([
            'uuid' => 'a', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now(),
        ]);

        $queue = app(SystemHealth::class)->report()['queue'];
        $this->assertSame([false, false, true], [$queue['ok'], $queue['stuck'], $queue['crashing']]);

        $this->get('/admin')->assertOk();
        Livewire::test(SystemHealthOverview::class)
            ->assertSee('jobs are crashing: 1 in the last hour')
            ->assertDontSee('Stuck');

        $this->artisan('leadsync:check')
            ->expectsOutputToContain('1 job(s) crashed in the last hour')
            ->doesntExpectOutputToContain('has waited');
    }
}
