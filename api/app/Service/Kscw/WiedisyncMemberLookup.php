<?php

namespace App\Service\Kscw;

use App\Models\Forms\Form;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * KSCW fork: "check in Wiedisync" on email fields.
 *
 * An email field with `wiedisync_lookup` only accepts an address that Wiedisync (the
 * club's member app) or ClubDesk knows for a current member. Optional per-field keys:
 *   - wiedisync_name_field     id of the name field: picks the member when a family shares
 *                              one address, and gets the member's name when left empty
 *   - wiedisync_section_field  id of a field that gets the member's section(s)
 *   - wiedisync_teams_field    id of a field that gets the member's team(s)
 *   - wiedisync_show_values    true = the live check also fills section/teams in the
 *                              respondent's browser. Default false: they only reach the
 *                              stored submission, so the public form never tells a stranger
 *                              which team someone plays in.
 *
 * Wiedisync answers on POST /kscw/opnform/v1/member-lookup and /signup (service token,
 * internal network only); see wiedisync `kscw-endpoints/src/opnform-members.js`.
 */
class WiedisyncMemberLookup
{
    public const FOUND = 'found';

    public const NOT_FOUND = 'not_found';

    public const AMBIGUOUS = 'ambiguous';

    public const UNAVAILABLE = 'unavailable';

    public static function isConfigured(): bool
    {
        return filled(config('kscw.wiedisync.url')) && filled(config('kscw.wiedisync.service_token'));
    }

    /** Email fields of the form with the Wiedisync check switched on. */
    public static function lookupFields(Form $form): array
    {
        return collect($form->properties ?? [])
            ->filter(fn ($p) => ($p['type'] ?? null) === 'email' && !empty($p['wiedisync_lookup']))
            ->values()
            ->all();
    }

    /** The typed name, when the email field points at a name field. */
    public static function nameValue(array $emailField, array $data): ?string
    {
        $id = $emailField['wiedisync_name_field'] ?? null;
        $value = $id ? ($data[$id] ?? null) : null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * Error message for a lookup result in the current (form) locale; null when the email
     * is fine. A member already signed up for the form's Wiedisync event is refused, so a
     * second submission can't happen (Wiedisync would ignore it anyway).
     */
    public static function message(array $result, array $emailField): ?string
    {
        $signedUp = $result['signed_up'] ?? null;
        if (($result['status'] ?? null) === self::FOUND && is_array($signedUp)) {
            return ($signedUp['status'] ?? null) === 'waitlisted'
                ? __('kscw.wiedisync.already_waitlisted', ['place' => (int) ($signedUp['place'] ?? 0)])
                : __('kscw.wiedisync.already_signed_up');
        }

        return match ($result['status'] ?? null) {
            self::FOUND => null,
            self::NOT_FOUND => __('kscw.wiedisync.not_found'),
            self::AMBIGUOUS => empty($emailField['wiedisync_name_field'])
                ? __('kscw.wiedisync.ambiguous_own_email')
                : __('kscw.wiedisync.ambiguous_name'),
            default => __('kscw.wiedisync.unavailable'),
        };
    }

    /**
     * @return array{status: string, name?: string, sections?: string[], teams?: string[]}
     */
    public function lookup(?string $email, ?string $name = null, ?Form $form = null): array
    {
        $email = mb_strtolower(trim((string) $email));
        if ($email === '') {
            return ['status' => self::NOT_FOUND];
        }
        if (!self::isConfigured()) {
            return ['status' => self::UNAVAILABLE];
        }

        // The rule, the controller fill and the live check ask the same question within
        // seconds; a short cache keeps that to one call. Errors are never cached.
        $slug = $form?->slug;
        $key = 'kscw:wiedisync:lookup:' . hash('sha256', $email . "\n" . mb_strtolower(trim((string) $name)) . "\n" . $slug);
        if (is_array($cached = Cache::get($key))) {
            return $cached;
        }

        try {
            $response = $this->client()->post('/kscw/opnform/v1/member-lookup', [
                'email' => $email,
                'name' => $name,
                'form_slug' => $slug,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Wiedisync member lookup failed', ['error' => $e->getMessage()]);

            return ['status' => self::UNAVAILABLE];
        }

        $status = $response->successful() ? $response->json('status') : null;
        if (!in_array($status, [self::FOUND, self::NOT_FOUND, self::AMBIGUOUS], true)) {
            Log::warning('Wiedisync member lookup: unexpected answer', ['http_status' => $response->status()]);

            return ['status' => self::UNAVAILABLE];
        }

        $result = ['status' => $status];
        if ($status === self::FOUND) {
            $result['name'] = is_string($response->json('name')) ? trim($response->json('name')) : '';
            $result['sections'] = self::strings($response->json('sections'));
            $result['teams'] = self::strings($response->json('teams'));
            $signedUp = $response->json('signed_up');
            if (is_array($signedUp) && in_array($signedUp['status'] ?? null, ['confirmed', 'waitlisted'], true)) {
                $result['signed_up'] = $signedUp;
            }
        }
        // "Not signed up yet" lives 10 s only: right after a submit the form must see the new sign-up.
        Cache::put($key, $result, isset($result['signed_up']) ? now()->addMinutes(2) : now()->addSeconds(10));

        return $result;
    }

    /**
     * Sign the submitter into the form's private Wiedisync event(s). Throws on any
     * failure so the queued listener retries.
     */
    public function signup(Form $form, ?string $submissionId, string $email, ?string $name): array
    {
        return $this->client()->post('/kscw/opnform/v1/signup', [
            'form_slug' => $form->slug,
            'submission_id' => $submissionId,
            'email' => mb_strtolower(trim($email)),
            'name' => $name,
        ])->throw()->json() ?? [];
    }

    /**
     * Is the form's Wiedisync event full? Then a submission joins its waiting list, and
     * the form says so before anyone answers. Only for forms with a Wiedisync-checked
     * email; any failure answers false (the form then looks as usual, and Wiedisync
     * still waitlists the sign-up and emails the member).
     */
    public function waitlist(Form $form): bool
    {
        if (!self::isConfigured() || empty(self::lookupFields($form))) {
            return false;
        }

        return Cache::remember('kscw:wiedisync:waitlist:' . $form->slug, now()->addSeconds(30), function () use ($form) {
            try {
                $response = $this->client()->post('/kscw/opnform/v1/form-status', ['form_slug' => $form->slug]);

                return $response->successful() && $response->json('waitlist') === true;
            } catch (\Throwable $e) {
                Log::warning('Wiedisync form status failed', ['error' => $e->getMessage()]);

                return false;
            }
        });
    }

    /**
     * Replace the mapped section/teams answers with Wiedisync's values — the respondent
     * does not get to pick their own team. Runs on validated data, so the email already
     * matched exactly one member.
     */
    public function fillSubmission(Form $form, array $data): array
    {
        foreach (self::lookupFields($form) as $field) {
            $email = $data[$field['id']] ?? null;
            if (!is_string($email) || trim($email) === '') {
                continue;
            }
            $result = $this->lookup($email, self::nameValue($field, $data), $form);
            if ($result['status'] === self::FOUND) {
                $data = array_merge($data, self::mappedValues($form, $field, $result, $data));
            }
        }

        return $data;
    }

    /**
     * Values for the mapped fields, keyed by field id and shaped for each field's type.
     * Section and teams always come from Wiedisync; the name field only gets the member's
     * name while `$data` has it empty — a typed name is the respondent's and stays.
     */
    public static function mappedValues(Form $form, array $emailField, array $result, array $data = []): array
    {
        $fields = collect($form->properties ?? [])->keyBy('id');
        $values = [];
        $nameId = $emailField['wiedisync_name_field'] ?? null;
        if ($nameId && $fields->has($nameId) && filled($result['name'] ?? null) && self::nameValue($emailField, $data) === null) {
            $values[$nameId] = self::shapeForField($fields[$nameId], [$result['name']]);
        }
        foreach (['wiedisync_section_field' => 'sections', 'wiedisync_teams_field' => 'teams'] as $key => $source) {
            $targetId = $emailField[$key] ?? null;
            if (!$targetId || !$fields->has($targetId)) {
                continue;
            }
            $values[$targetId] = self::shapeForField($fields[$targetId], $result[$source] ?? []);
        }

        return $values;
    }

    /** select → first value, multi_select → list, anything else → "a, b". */
    private static function shapeForField(array $field, array $values): mixed
    {
        $type = $field['type'] ?? 'text';
        if (in_array($type, ['select', 'multi_select'], true)) {
            // Prefer the field's own spelling of an option ("volleyball" → "Volleyball").
            $options = array_column($field[$type]['options'] ?? $field['options'] ?? [], 'name');
            $values = array_map(function ($value) use ($options) {
                foreach ($options as $option) {
                    if (mb_strtolower((string) $option) === mb_strtolower($value)) {
                        return $option;
                    }
                }

                return $value;
            }, $values);

            return $type === 'multi_select' ? array_values($values) : ($values[0] ?? null);
        }

        return $values ? implode(', ', $values) : null;
    }

    private static function strings(mixed $value): array
    {
        return array_values(array_filter((array) $value, fn ($v) => is_string($v) && $v !== ''));
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('kscw.wiedisync.url'), '/'))
            ->withHeaders(['X-KSCW-Service-Token' => (string) config('kscw.wiedisync.service_token')])
            ->acceptJson()
            ->asJson()
            ->timeout(max(1, (int) config('kscw.wiedisync.timeout', 5)));
    }
}
