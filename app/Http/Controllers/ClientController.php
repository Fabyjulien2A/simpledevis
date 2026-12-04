<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\User;
use App\Services\SuperPdp\DeclaredBillingAddress;
use App\Models\Invoice;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Contrôleur de gestion des clients.
 *
 * Permet à l'utilisateur connecté de :
 * - voir la liste de ses clients
 * - créer un client
 * - modifier un client
 * - supprimer un client
 */
class ClientController extends Controller
{
    /**
     * Affiche la liste des clients de l'utilisateur connecté.
     */

    public function index(): View
{
    $search = trim((string) request('search'));

    $clients = Client::query()
        ->where('user_id', auth()->id())

        ->when(
            $search !== '',
            function ($query) use ($search) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery
                        ->where('first_name', 'like', '%' . $search . '%')
                        ->orWhere('last_name', 'like', '%' . $search . '%')
                        ->orWhere('company_name', 'like', '%' . $search . '%')
                        ->orWhere('email', 'like', '%' . $search . '%')
                        ->orWhere('phone', 'like', '%' . $search . '%')
                        ->orWhere('city', 'like', '%' . $search . '%');
                });
            }
        )

        ->latest()
        ->paginate(10)
        ->withQueryString();

    return view(
        'clients.index',
        compact('clients')
    );
}

    /**
     * Affiche le formulaire de création d'un client.
     */
    public function create(): View
    {
        return view('clients.create');
    }

    /**
     * Enregistre un nouveau client en base de données.
     */
    public function store(Request $request): RedirectResponse
    {

        $user = auth()->user();

        // Validation des données du formulaire
        $validated = $request->validate([
            'company_name' => ['nullable', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'city' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],

            ...DeclaredBillingAddress::rules(),
            'client_type' => ['required', 'in:individual,professional'],
            'country_code' => ['required', 'string', 'size:2'],
            'siret' => ['nullable', 'string'],
            'vat_number' => ['nullable', 'string'],
        ]);

        if (array_key_exists('billing_electronic_address', $validated)) {
            $validated['billing_electronic_address'] = DeclaredBillingAddress::validate($validated['billing_electronic_address'], $validated['siret'] ?? null);
        }
        $created = DB::transaction(function () use ($user, $validated) {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($locked->remainingFreeClients() === 0) {
                return false;
            }
            $locked->clients()->create($validated);

            return true;
        });
        if (! $created) {
            return back()->withInput()->with('error', 'Tu as atteint la limite de 5 clients. Passe à une offre supérieure.');
        }

        return redirect()
            ->route('clients.index')
            ->with('success', 'Client ajouté avec succès.');
    }

    /**
     * Affiche le détail d'un client.
     */
    public function show(Client $client): View
    {
        // Sécurisation : on vérifie que le client appartient bien à l'utilisateur connecté
        $this->authorizeClient($client);

        return view('clients.show', compact('client'));
    }

    /**
     * Affiche le formulaire d'édition d'un client.
     */
    public function edit(Client $client): View
    {
        $this->authorizeClient($client);

        return view('clients.edit', compact('client'));
    }

    /**
     * Met à jour un client existant.
     */
    public function update(Request $request, Client $client): RedirectResponse
    {
        $this->authorizeClient($client);

        $validated = $request->validate([
            'company_name' => ['nullable', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'city' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],

            ...DeclaredBillingAddress::rules(),
            'client_type' => ['required', 'in:individual,professional'],
            'country_code' => ['required', 'string', 'size:2'],
            'siret' => ['nullable', 'string', 'max:20'],
            'vat_number' => ['nullable', 'string', 'max:30'],
        ]);

        DB::transaction(function () use ($client, $validated) {
            $locked = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $this->authorizeClient($locked);
            if (array_key_exists('billing_electronic_address', $validated) || array_key_exists('siret', $validated)) {
                $validated['billing_electronic_address'] = DeclaredBillingAddress::validate(
                    array_key_exists('billing_electronic_address', $validated) ? $validated['billing_electronic_address'] : $locked->billing_electronic_address,
                    array_key_exists('siret', $validated) ? $validated['siret'] : $locked->siret,
                );
            }
            $locked->update($validated);
        });

        return redirect()
            ->route('clients.index')
            ->with('success', 'Client mis à jour avec succès.');
    }

    /**
     * Supprime un client.
     */
    public function destroy(Client $client): RedirectResponse
    {
        $this->authorizeClient($client);

        $deleted = DB::transaction(function () use ($client) {
            // Comme la finalisation : utilisateur, factures, puis client.
            DB::table('users')->where('id', auth()->id())->lockForUpdate()->firstOrFail();
            $invoices = Invoice::where('client_id', $client->id)->orderBy('id')
                ->lockForUpdate()->get(['id', 'document_status']);
            $lockedClient = Client::whereKey($client->id)->lockForUpdate()->firstOrFail();
            $this->authorizeClient($lockedClient);

            if ($invoices->contains('document_status', 'issued')) {
                return false;
            }

            $lockedClient->delete();

            return true;
        });

        if (! $deleted) {
            return redirect()->route('clients.index')->with('error',
                'Ce client ne peut pas être supprimé car il possède au moins une facture définitive.');
        }

        return redirect()
            ->route('clients.index')
            ->with('success', 'Client supprimé avec succès.');
    }

    /**
     * Vérifie qu'un client appartient bien à l'utilisateur connecté.
     *
     * Si ce n'est pas le cas, on renvoie une erreur 403.
     */
    private function authorizeClient(Client $client): void
    {
        abort_if($client->user_id !== auth()->id(), 403);
    }
}
