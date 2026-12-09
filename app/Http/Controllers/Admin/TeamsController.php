<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\PostToTeams;
use App\Teams\TeamsError;
use App\Teams\TeamsSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\View\View;
use Throwable;

class TeamsController extends Controller
{
    public function show(TeamsSettings $settings): View
    {
        $all = $settings->all();

        return view('admin.teams', ['options' => $all, 'hasSecret' => $all['secret'] !== null, 'hasWebhook' => $all['webhook'] !== null]);
    }

    public function update(Request $request, TeamsSettings $settings): RedirectResponse
    {
        $data = $request->validate([
            'tenant_id' => ['nullable', 'uuid'],
            'client_id' => ['nullable', 'uuid'],
            'secret' => ['nullable', 'string', 'max:500'],
            'webhook' => ['nullable', 'string', 'max:2000', function (string $attribute, mixed $value, \Closure $fail) {
                if (! TeamsSettings::webhookAllowed((string) $value)) {
                    $fail('Paste the address Teams gave you for the workflow: it starts https:// and is on a Microsoft address.');
                }
            }],
        ], ['tenant_id.uuid' => 'The directory (tenant) ID looks like 00000000-0000-0000-0000-000000000000.',
            'client_id.uuid' => 'The application (client) ID looks like 00000000-0000-0000-0000-000000000000.']);

        $settings->save([
            'tenant_id' => $data['tenant_id'] ?? null,
            'client_id' => $data['client_id'] ?? null,
            'show_busy' => $request->boolean('show_busy'),
            'skip_in_meeting' => $request->boolean('skip_in_meeting'),
            'notify_missed' => $request->boolean('notify_missed'),
            'notify_voicemail' => $request->boolean('notify_voicemail'),
        ], $data['secret'] ?? null, $data['webhook'] ?? null);

        return back()->with('status', 'Teams settings saved. The client secret and the workflow address are stored encrypted and not shown again.');
    }

    /** Checks the app registration and its permissions. */
    public function test(TeamsSettings $settings): RedirectResponse
    {
        if (($client = $settings->client()) === null) {
            return back()->withErrors(['test' => 'Save the directory ID, application ID and client secret first.']);
        }
        try {
            $client->check();
        } catch (TeamsError $e) {
            return back()->withErrors(['test' => $e->getMessage()]);
        } catch (Throwable) {
            return back()->withErrors(['test' => 'Could not reach Microsoft.']);
        }

        return back()->with('status', 'Connected to Microsoft 365: presence can be read and set.');
    }

    /** Posts a test card to the channel. */
    public function testPost(TeamsSettings $settings): RedirectResponse
    {
        $url = $settings->all()['webhook'];
        if ($url === null || ! TeamsSettings::webhookAllowed($url)) {
            return back()->withErrors(['test' => 'Save the workflow address first.']);
        }
        try {
            Http::timeout(10)->withoutRedirecting()->asJson()
                ->post($url, PostToTeams::card('QuaverDesk is connected', ['Posts here' => 'Missed calls and new voicemails'], []))->throw();
        } catch (Throwable) {
            return back()->withErrors(['test' => 'Teams did not accept the test post. Check the workflow is switched on and the address is complete.']);
        }

        return back()->with('status', 'Posted a test card to Teams.');
    }

    public function forget(Request $request, TeamsSettings $settings): RedirectResponse
    {
        $what = $request->input('what') === 'webhook' ? 'webhook' : 'secret';
        $settings->forget($what);

        return back()->with('status', $what === 'webhook' ? 'Workflow address removed. Nothing is posted to Teams now.' : 'Client secret removed. Teams presence is off.');
    }
}
