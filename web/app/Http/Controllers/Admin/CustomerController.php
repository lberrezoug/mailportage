<?php

namespace App\Http\Controllers\Admin;

use App\Admin\Customers;
use App\Admin\Journal;
use App\Security\ServerName;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class CustomerController
{
    /** Text shown in tables, emails and terminals: no control character. */
    private const NAME = ['required', 'string', 'max:200', 'not_regex:/\p{C}/u'];

    public function __construct(private readonly Customers $customers) {}

    public function index(Request $request): View
    {
        $q = trim($request->validate(['q' => 'nullable|string|max:200'])['q'] ?? '');

        return view('admin.customers', ['customers' => $this->customers->all($q), 'q' => $q]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['organisation' => self::NAME, 'name' => self::NAME, 'email' => 'required|email|max:320']);
        $id = $this->customers->create($data['organisation'], $data['name'], $data['email'])
            ?? throw ValidationException::withMessages(['email' => __('users.taken')]);

        return redirect("/admin/customers/$id")->with('status', __('users.invited', ['email' => $data['email']]));
    }

    public function show(string $customer, Journal $journal): View
    {
        $c = $this->customers->find($customer);

        return view('admin.customer', ['customer' => $c, 'users' => $this->customers->users($c->id), 'transfers' => $this->customers->transfers($c->id),
            'domains' => $this->customers->domains($c->id), 'exceptions' => $this->customers->exceptions($c->id),
            'entries' => array_slice($journal->entries($c->id, '', null, 10), 0, 10)]);
    }

    public function update(Request $request, string $customer): RedirectResponse
    {
        $c = $this->customers->find($customer);
        $data = $request->validate(['name' => self::NAME, 'max_running' => 'required|integer|between:1,200', 'max_mailboxes' => 'required|integer|between:1,100000',
            'secret_days' => 'required|integer|between:1,365', 'always_approve' => 'boolean']);
        $this->customers->update($c->id, ['name' => $data['name'], 'max_running' => (int) $data['max_running'], 'max_mailboxes' => (int) $data['max_mailboxes'],
            'secret_days' => (int) $data['secret_days'], 'always_approve' => (bool) ($data['always_approve'] ?? false)]);

        return $this->back($c->id, __('admin.saved'));
    }

    public function status(Request $request, string $customer): RedirectResponse
    {
        $c = $this->customers->find($customer);
        $suspended = (bool) $request->validate(['suspended' => 'required|boolean'])['suspended'];
        $this->customers->suspend($c->id, $suspended);

        return $this->back($c->id, __($suspended ? 'admin.suspended_done' : 'admin.active_done', ['name' => $c->name]));
    }

    public function invite(Request $request, string $customer): RedirectResponse
    {
        $c = $this->customers->find($customer);
        $data = $request->validate(['name' => self::NAME, 'email' => 'required|email|max:320', 'role' => 'required|in:manager,viewer']);
        if (! $this->customers->invite($c->id, $data['name'], $data['email'], $data['role'])) {
            throw ValidationException::withMessages(['email' => __('users.taken')]);
        }

        return $this->back($c->id, __('users.invited', ['email' => $data['email']]));
    }

    public function inviteAgain(string $customer, string $user): RedirectResponse
    {
        return $this->back($customer, __('users.invited', ['email' => $this->customers->inviteAgain($customer, $user)->email]));
    }

    public function resetTwoFactor(string $customer, string $user): RedirectResponse
    {
        return $this->back($customer, __('users.two_factor_reset', ['name' => $this->customers->resetTwoFactor($customer, $user)->name]));
    }

    public function addDomain(Request $request, string $customer): RedirectResponse
    {
        $c = $this->customers->find($customer);
        $domain = $this->host($request, 'domain', 'admin.domain_invalid');
        if (! $this->customers->addDomain($c->id, $domain)) {
            throw ValidationException::withMessages(['domain' => __('admin.domain_taken', ['domain' => $domain])]);
        }

        return $this->back($c->id, __('admin.saved'));
    }

    public function removeDomain(Request $request, string $customer): RedirectResponse
    {
        $this->customers->removeDomain($this->customers->find($customer)->id, $this->host($request, 'domain', 'admin.domain_invalid'));

        return $this->back($customer, __('admin.saved'));
    }

    public function allowCertificate(Request $request, string $customer): RedirectResponse
    {
        $this->customers->allowCertificate($this->customers->find($customer)->id, $this->host($request, 'host', 'messages.invalid_server'), $request->user());

        return $this->back($customer, __('admin.saved'));
    }

    public function refuseCertificate(Request $request, string $customer): RedirectResponse
    {
        $this->customers->refuseCertificate($this->customers->find($customer)->id, $this->host($request, 'host', 'messages.invalid_server'));

        return $this->back($customer, __('admin.saved'));
    }

    private function host(Request $request, string $field, string $message): string
    {
        $host = ServerName::normalise((string) $request->validate([$field => 'required|string|max:253'])[$field]);

        return ServerName::valid($host) ? $host : throw ValidationException::withMessages([$field => __($message)]);
    }

    private function back(string $customer, string $status): RedirectResponse
    {
        return redirect("/admin/customers/$customer")->with('status', $status);
    }
}
