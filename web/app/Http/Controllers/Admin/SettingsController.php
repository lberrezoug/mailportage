<?php

namespace App\Http\Controllers\Admin;

use App\Admin\Supervision;
use App\Mail\Notice;
use App\Security\Audit;
use App\Security\ServerName;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

final class SettingsController
{
    public function show(Supervision $supervision): View
    {
        return view('admin.settings', ['settings' => $supervision->settings(), 'limits' => DB::connection('admin')->select('select host, max_running from host_limits order by host')]);
    }

    public function save(Request $request, Audit $audit): RedirectResponse
    {
        $name = ['nullable', 'string', 'max:60', 'not_regex:/\p{C}/u'];
        $data = $request->validate(['product_name' => $name, 'operator_name' => $name, 'destination_mode' => 'required|in:any,own', 'own_hosts' => 'nullable|string|max:20000',
            'max_running' => 'required|integer|between:1,200', 'max_per_host' => 'required|integer|between:1,200', 'max_memory_mb' => 'required|integer|between:512,1048576',
            'tenant_memory_percent' => 'required|integer|between:10,100', 'errors_before_hold' => 'required|integer|between:1,1000', 'host_limits' => 'nullable|string|max:20000']);
        $hosts = $this->lines('own_hosts', $data['own_hosts'] ?? '', '/^(\S+)$/');
        if ($data['destination_mode'] === 'own' && $hosts === []) {
            throw ValidationException::withMessages(['own_hosts' => __('admin.own_hosts_needed')]);
        }
        $limits = $this->lines('host_limits', $data['host_limits'] ?? '', '/^(\S+)\s+([1-9]\d{0,3})$/');
        $db = DB::connection('admin');
        $db->transaction(function () use ($db, $data, $hosts, $limits): void {
            $db->update('update settings set product_name = ?, operator_name = ?, destination_mode = ?, own_hosts = array(select json_array_elements_text(?::json)),
                max_running = ?, max_per_host = ?, max_memory_mb = ?, tenant_memory_percent = ?, errors_before_hold = ?',
                [$data['product_name'] ?? '', $data['operator_name'] ?? '', $data['destination_mode'], json_encode(array_keys($hosts)), $data['max_running'],
                    $data['max_per_host'], $data['max_memory_mb'], $data['tenant_memory_percent'], $data['errors_before_hold']]);
            $db->delete('delete from host_limits');
            foreach ($limits as $host => $max) {
                $db->insert('insert into host_limits (host, max_running) values (?, ?)', [$host, $max]);
            }
        });
        $audit->record('service.settings_changed', null, ['destination_mode' => $data['destination_mode'], 'max_running' => (int) $data['max_running'], 'max_memory_mb' => (int) $data['max_memory_mb']]);

        return redirect('/admin/settings')->with('status', __('admin.saved'));
    }

    public function testEmail(Request $request): RedirectResponse
    {
        try {
            Mail::to($request->user()->email)->send(new Notice('test', [], '/admin/settings'));
        } catch (Throwable $e) {
            report($e);
            // The answer of the mail server may hold its password: it only goes to the log.
            throw ValidationException::withMessages(['email' => __('admin.test_failed')]);
        }

        return redirect('/admin/settings')->with('status', __('admin.test_sent', ['email' => $request->user()->email]));
    }

    /** @return array<string, int> one server per line, with its number when there is one */
    private function lines(string $field, string $text, string $form): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $host = preg_match($form, trim($line), $m) === 1 ? ServerName::normalise($m[1]) : '';
            if (! ServerName::valid($host)) {
                throw ValidationException::withMessages([$field => __('admin.line_invalid', ['line' => $i + 1])]);
            }
            $out[$host] = (int) ($m[2] ?? 0);
        }

        return $out;
    }
}
