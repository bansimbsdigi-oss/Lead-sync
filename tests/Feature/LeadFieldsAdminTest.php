<?php

namespace Tests\Feature;

use App\Filament\Resources\LeadFields\Pages\ListLeadFields;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\Leads\Pages\ViewLead;
use App\Models\Client;
use App\Models\LandingPage;
use App\Models\Lead;
use App\Models\LeadField;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LeadFieldsAdminTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private LandingPage $page;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        $this->client = Client::factory()->create();
        $this->page = LandingPage::factory()->for($this->client)->create();
        $this->lead = $this->makeLead(['utm_source' => 'facebook', 'city' => 'Pune']);
        $this->lead->sources()->create([
            'landing_page_id' => $this->page->id, 'submitted_at' => now(), 'fields' => ['utm_source' => 'google-ads'],
        ]);

        $this->actingAs(User::factory()->create());
    }

    private function makeLead(?array $fields): Lead
    {
        return Lead::factory()->for($this->page)->create(['client_id' => $this->client->id, 'fields' => $fields]);
    }

    private function field(string $key): LeadField
    {
        return LeadField::where('key', $key)->sole();
    }

    private function addField(string $key, string $label): LeadField
    {
        return LeadField::create(['key' => $key, 'match_key' => str_replace('_', '', $key), 'label' => $label]);
    }

    #[Test]
    public function the_leads_table_has_a_hidden_column_per_field(): void
    {
        $column = 'field_'.$this->field('utm_source')->id;
        $empty = $this->makeLead(null);

        Livewire::test(ListLeads::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$this->lead, $empty])
            ->assertTableColumnExists($column)
            ->assertDontSee('facebook')
            ->assertTableColumnStateSet($column, 'facebook', $this->lead)
            ->assertTableColumnStateSet($column, null, $empty);
    }

    #[Test]
    public function a_switched_on_column_shows_the_value_cut_short(): void
    {
        $long = str_repeat('a', 40).'-the-end';
        $this->lead->update(['fields' => ['utm_source' => $long]]);
        $name = 'field_'.$this->field('utm_source')->id;

        $component = Livewire::test(ListLeads::class);
        $columns = array_map(
            fn (array $column) => $column['name'] === $name ? [...$column, 'isToggled' => true] : $column,
            $component->get('tableColumns'),
        );

        $component->call('applyTableColumnManager', $columns)
            ->assertSee(str_repeat('a', 40).'...');
    }

    #[Test]
    public function merged_fields_get_no_column_and_the_list_is_read_once(): void
    {
        $old = $this->addField('source', 'Source');
        $old->update(['merged_into_id' => $this->field('utm_source')->id]);
        $this->makeLead(['utm_source' => 'x']);
        $this->makeLead(['utm_source' => 'y']);

        DB::enableQueryLog();

        Livewire::test(ListLeads::class)->assertTableColumnDoesNotExist("field_{$old->id}");

        $reads = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'lead_fields'));
        $this->assertCount(1, $reads);
    }

    #[Test]
    public function the_lead_page_lists_the_form_fields(): void
    {
        $this->lead->update(['fields' => ['utm_source' => 'facebook', 'not_listed' => 'kept anyway']]);

        Livewire::test(ViewLead::class, ['record' => $this->lead->id])
            ->assertSee('Form fields')
            ->assertSee('Utm Source')
            ->assertSee('facebook')
            ->assertSee('not_listed')
            ->assertSee('kept anyway')
            ->assertSee('Utm Source: google-ads');
    }

    #[Test]
    public function a_lead_without_fields_has_no_form_fields_section(): void
    {
        $empty = $this->makeLead(null);
        $empty->sources()->create(['landing_page_id' => $this->page->id, 'submitted_at' => now()]);

        $this->get("/admin/leads/{$empty->id}")->assertOk();

        Livewire::test(ViewLead::class, ['record' => $empty->id])
            ->assertDontSee('Utm Source')
            ->assertSee('Landing pages submitted on');
    }

    #[Test]
    public function the_lead_fields_page_lists_merged_and_unmerged_fields(): void
    {
        $old = $this->addField('source', 'Old Source');
        $old->update(['merged_into_id' => $this->field('utm_source')->id]);

        $this->get('/admin/lead-fields')->assertOk();
        $this->get('/admin/lead-fields/create')->assertNotFound();

        Livewire::test(ListLeadFields::class)
            ->searchTable('source')
            ->assertCanSeeTableRecords([$old, $this->field('utm_source')])
            ->assertTableColumnStateSet('used_as', 'Utm Source', $old)
            ->assertTableColumnStateSet('used_as', null, $this->field('utm_source'));
    }

    #[Test]
    public function only_the_name_of_a_field_can_be_changed(): void
    {
        $field = $this->field('utm_source');

        Livewire::test(ListLeadFields::class)
            ->callAction(TestAction::make('edit')->table($field), ['label' => 'Ad source', 'key' => 'other', 'match_key' => 'other'])
            ->assertHasNoFormErrors();

        $field->refresh();
        $this->assertSame('Ad source', $field->label);
        $this->assertSame('utm_source', $field->key);
        $this->assertSame('utmsource', $field->match_key);
    }

    #[Test]
    public function merging_moves_the_values_and_marks_the_field(): void
    {
        $city = $this->addField('city', 'City');
        $town = $this->addField('town', 'Town');

        Livewire::test(ListLeadFields::class)
            ->mountAction(TestAction::make('merge')->table($city))
            ->assertMountedActionModalSee('All values of City move to the field you pick.')
            ->fillForm(['target_id' => $town->id])
            ->assertMountedActionModalSee('New leads that send City are saved as Town. This cannot be undone.')
            ->callMountedAction()
            ->assertHasNoFormErrors()
            ->assertNotified('City merged into Town');

        $this->assertSame($town->id, $city->refresh()->merged_into_id);
        $this->assertSame(['utm_source' => 'facebook', 'town' => 'Pune'], $this->lead->refresh()->fields);
    }

    #[Test]
    public function a_field_cannot_be_merged_into_itself(): void
    {
        $city = $this->addField('city', 'City');

        Livewire::test(ListLeadFields::class)
            ->callAction(TestAction::make('merge')->table($city), ['target_id' => $city->id])
            ->assertHasFormErrors(['target_id']);

        $this->assertNull($city->refresh()->merged_into_id);
    }

    #[Test]
    public function a_refused_merge_says_why(): void
    {
        $city = $this->addField('city', 'City');
        $town = $this->addField('town', 'Town');
        $place = $this->addField('place', 'Place');
        $city->update(['merged_into_id' => $town->id]);

        Livewire::test(ListLeadFields::class)
            ->callAction(TestAction::make('merge')->table($city), ['target_id' => $place->id])
            ->assertNotified('Could not merge');

        $this->assertSame($town->id, $city->refresh()->merged_into_id);
    }
}
