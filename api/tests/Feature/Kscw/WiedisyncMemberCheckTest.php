<?php

use App\Listeners\Kscw\NotifyWiedisyncSignup;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

// KSCW fork: "check in Wiedisync" on email fields (App\Service\Kscw\WiedisyncMemberLookup).

const WIEDISYNC = 'http://directus-test:8055';

function wiedisyncForm($test, array $emailOptions = [])
{
    $user = $test->actingAsUser();
    $workspace = $test->createUserWorkspace($user);
    $form = $test->createForm($user, $workspace);

    $name = collect($form->properties)->firstWhere('name', 'Name');
    $section = ['id' => 'section_' . Str::random(6), 'name' => 'Sektion', 'type' => 'select',
        'select' => ['options' => [['id' => 'v', 'name' => 'Volleyball'], ['id' => 'b', 'name' => 'Basketball']]]];
    $teams = ['id' => 'teams_' . Str::random(6), 'name' => 'Teams', 'type' => 'text'];

    $properties = collect($form->properties)->map(function ($p) use ($emailOptions, $name, $section, $teams) {
        if ($p['type'] !== 'email') {
            return $p;
        }

        return array_merge($p, [
            'wiedisync_lookup' => true,
            'wiedisync_name_field' => $name['id'],
            'wiedisync_section_field' => $section['id'],
            'wiedisync_teams_field' => $teams['id'],
        ], $emailOptions);
    })->push($section)->push($teams)->all();
    $form->properties = $properties;
    $form->save();

    return [$form, collect($properties)->firstWhere('type', 'email'), $name, $section, $teams];
}

function fakeWiedisync(array $lookup, int $status = 200): void
{
    Http::fake([
        WIEDISYNC . '/kscw/opnform/v1/member-lookup' => Http::response($lookup, $status),
        WIEDISYNC . '/kscw/opnform/v1/signup' => Http::response(['status' => 'found', 'events' => [7]]),
    ]);
}

beforeEach(function () {
    Config::set('kscw.wiedisync.url', WIEDISYNC);
    Config::set('kscw.wiedisync.service_token', 'secret-token');
    Cache::flush();
});

describe('submit', function () {
    it('accepts a member, writes section + teams from Wiedisync and signs them up', function () {
        fakeWiedisync(['status' => 'found', 'sections' => ['volleyball'], 'teams' => ['H1', 'H3']]);
        [$form, $email, $name, $section, $teams] = wiedisyncForm($this);

        $this->postJson(route('forms.answer', $form->slug), [
            $email['id'] => 'Anna@Example.com',
            $name['id'] => 'Anna Müller',
            $teams['id'] => 'typed by the respondent',
        ])->assertSuccessful();

        $data = $form->submissions()->latest()->first()->data;
        expect($data[$section['id']])->toBe('Volleyball'); // the select's own spelling
        expect($data[$teams['id']])->toBe('H1, H3');        // overwrites what was typed

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/member-lookup')
            && $r->header('X-KSCW-Service-Token') === ['secret-token']
            && $r['email'] === 'anna@example.com' && $r['name'] === 'Anna Müller');
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/signup')
            && $r['form_slug'] === $form->slug && $r['email'] === 'anna@example.com');
        // rule + controller fill share one cached lookup
        Http::assertSentCount(2);
    });

    it('refuses a member who is already signed up or on the waiting list', function () {
        [$form, $email, $name] = wiedisyncForm($this);
        $post = fn () => $this->postJson(route('forms.answer', $form->slug), [$email['id'] => 'anna@example.com', $name['id'] => 'Anna']);

        fakeWiedisync(['status' => 'found', 'signed_up' => ['status' => 'confirmed']]);
        $post()->assertStatus(422)->assertJsonValidationErrors([$email['id'] => 'already signed up']);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/member-lookup') && $r['form_slug'] === $form->slug);

        Cache::flush();
        Http::swap(new \Illuminate\Http\Client\Factory());
        fakeWiedisync(['status' => 'found', 'signed_up' => ['status' => 'waitlisted', 'place' => 3]]);
        $post()->assertStatus(422)->assertJsonValidationErrors([$email['id'] => 'waiting list (place 3)']);
        expect($form->submissions()->count())->toBe(0);
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/signup'));
    });

    it('refuses an unknown email on the email field', function () {
        fakeWiedisync(['status' => 'not_found']);
        [$form, $email, $name] = wiedisyncForm($this);

        $this->postJson(route('forms.answer', $form->slug), [$email['id'] => 'nobody@example.com', $name['id'] => 'X'])
            ->assertStatus(422)
            ->assertJsonValidationErrors([$email['id'] => 'Wiedisync']);
        expect($form->submissions()->count())->toBe(0);
        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/signup'));
    });

    it('asks for the name when a family shares the address, in the form language', function () {
        fakeWiedisync(['status' => 'ambiguous']);
        [$form, $email, $name] = wiedisyncForm($this);
        $form->update(['language' => 'de']);

        $this->postJson(route('forms.answer', $form->slug), [$email['id'] => 'family@example.com', $name['id'] => 'Müller'])
            ->assertStatus(422)
            ->assertJsonValidationErrors([$email['id'] => 'Namen']);
    });

    it('refuses rather than accepting unchecked when Wiedisync is down', function () {
        fakeWiedisync(['error' => 'boom'], 500);
        [$form, $email, $name] = wiedisyncForm($this);

        $this->postJson(route('forms.answer', $form->slug), [$email['id'] => 'anna@example.com', $name['id'] => 'Anna'])
            ->assertStatus(422)
            ->assertJsonValidationErrors([$email['id'] => 'try again']);
    });

    it('stays out of the way when the fork is not configured', function () {
        Config::set('kscw.wiedisync.url', null);
        Http::fake();
        [$form, $email, $name] = wiedisyncForm($this);

        $this->postJson(route('forms.answer', $form->slug), [$email['id'] => 'anyone@example.com', $name['id'] => 'A'])
            ->assertSuccessful();
        Http::assertNothingSent();
    });

    it('leaves email fields without the option alone', function () {
        Http::fake();
        $user = $this->actingAsUser();
        $form = $this->createForm($user, $this->createUserWorkspace($user));
        $email = collect($form->properties)->firstWhere('type', 'email');

        $this->postJson(route('forms.answer', $form->slug), [$email['id'] => 'anyone@example.com'])->assertSuccessful();
        Http::assertNothingSent();
    });
});

describe('name field', function () {
    it('fills an empty name from Wiedisync on submit, keeps a typed one', function () {
        fakeWiedisync(['status' => 'found', 'name' => 'Anna Müller', 'sections' => ['Volleyball'], 'teams' => ['H1']]);
        [$form, $email, $name] = wiedisyncForm($this);

        $this->postJson(route('forms.answer', $form->slug), [$email['id'] => 'anna@example.com'])->assertSuccessful();
        expect($form->submissions()->latest('id')->first()->data[$name['id']])->toBe('Anna Müller');

        $this->postJson(route('forms.answer', $form->slug), [$email['id'] => 'anna@example.com', $name['id'] => 'Anna M.'])->assertSuccessful();
        expect($form->submissions()->latest('id')->first()->data[$name['id']])->toBe('Anna M.');
    });

    it('live check fills the name only with show-values on and only while it is empty', function () {
        fakeWiedisync(['status' => 'found', 'name' => 'Anna Müller', 'sections' => ['Volleyball'], 'teams' => ['H1']]);
        [$form, $email, $name, $section] = wiedisyncForm($this, ['wiedisync_show_values' => true]);

        $this->postJson(route('forms.wiedisync-lookup', $form->slug), ['field_id' => $email['id'], 'email' => 'anna@example.com'])
            ->assertJsonPath('fill.' . $name['id'], 'Anna Müller')
            ->assertJsonPath('fill.' . $section['id'], 'Volleyball');
        $this->postJson(route('forms.wiedisync-lookup', $form->slug), ['field_id' => $email['id'], 'email' => 'anna@example.com', 'name' => 'Anna'])
            ->assertJsonMissingPath('fill.' . $name['id']);

        $this->actingAsGuest();
        [$private, $privateEmail] = wiedisyncForm($this);
        $this->postJson(route('forms.wiedisync-lookup', $private->slug), ['field_id' => $privateEmail['id'], 'email' => 'anna@example.com'])
            ->assertExactJson(['status' => 'found', 'message' => null]);
    });
});

describe('live check', function () {
    it('answers found without revealing section and teams by default', function () {
        fakeWiedisync(['status' => 'found', 'sections' => ['Volleyball'], 'teams' => ['H1']]);
        [$form, $email] = wiedisyncForm($this);

        $this->postJson(route('forms.wiedisync-lookup', $form->slug), ['field_id' => $email['id'], 'email' => 'anna@example.com'])
            ->assertSuccessful()
            ->assertExactJson(['status' => 'found', 'message' => null]);
    });

    it('returns the values to fill when the field opted in', function () {
        fakeWiedisync(['status' => 'found', 'sections' => ['Basketball'], 'teams' => ['Herren 2 H3']]);
        [$form, $email, , $section, $teams] = wiedisyncForm($this, ['wiedisync_show_values' => true]);

        $this->postJson(route('forms.wiedisync-lookup', $form->slug), ['field_id' => $email['id'], 'email' => 'max@example.com'])
            ->assertSuccessful()
            ->assertJson(['status' => 'found', 'fill' => [$section['id'] => 'Basketball', $teams['id'] => 'Herren 2 H3']]);
    });

    it('gives the not-found message and skips malformed addresses', function () {
        fakeWiedisync(['status' => 'not_found']);
        [$form, $email] = wiedisyncForm($this);

        $this->postJson(route('forms.wiedisync-lookup', $form->slug), ['field_id' => $email['id'], 'email' => 'nobody@example.com'])
            ->assertJson(['status' => 'not_found'])
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'Wiedisync'));
        $this->postJson(route('forms.wiedisync-lookup', $form->slug), ['field_id' => $email['id'], 'email' => 'anna@'])
            ->assertJson(['status' => 'skipped']);
        Http::assertSentCount(1);
    });

    it('404s for a field without the option and refuses closed forms', function () {
        fakeWiedisync(['status' => 'found']);
        [$form, $email, $name] = wiedisyncForm($this);

        $this->postJson(route('forms.wiedisync-lookup', $form->slug), ['field_id' => $name['id'], 'email' => 'a@example.com'])
            ->assertNotFound();
        $form->update(['visibility' => 'draft']);
        $this->postJson(route('forms.wiedisync-lookup', $form->slug), ['field_id' => $email['id'], 'email' => 'a@example.com'])
            ->assertForbidden();
    });
});

describe('sign-up listener', function () {
    it('throws on a Wiedisync error so the queue retries', function () {
        Http::fake([WIEDISYNC . '/*' => Http::response(['error' => 'down'], 503)]);
        [$form, $email] = wiedisyncForm($this);

        $event = new \App\Events\Forms\FormSubmitted($form, [$email['id'] => 'anna@example.com', 'submission_id' => 5]);
        expect(fn () => (new NotifyWiedisyncSignup())->handle($event))->toThrow(\Illuminate\Http\Client\RequestException::class);
    });
});

describe('waiting list', function () {
    it('flags the public form when its Wiedisync event is full', function () {
        Http::fake([WIEDISYNC . '/kscw/opnform/v1/form-status' => Http::response(['waitlist' => true])]);
        [$form] = wiedisyncForm($this);

        $this->getJson(route('forms.show', $form->slug))->assertJsonPath('kscw_waitlist', true);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/form-status') && $r['form_slug'] === $form->slug);
    });

    it('shows the form as usual when Wiedisync fails or the form has no member check', function () {
        Http::fake([WIEDISYNC . '/kscw/opnform/v1/form-status' => Http::response([], 500)]);
        [$form] = wiedisyncForm($this);
        $this->getJson(route('forms.show', $form->slug))->assertJsonPath('kscw_waitlist', false);

        $plain = $this->createForm($form->creator, $form->workspace);
        $this->getJson(route('forms.show', $plain->slug))->assertJsonPath('kscw_waitlist', false);
        Http::assertSentCount(1);
    });
});
