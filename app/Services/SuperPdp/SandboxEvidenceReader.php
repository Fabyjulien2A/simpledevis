<?php

namespace App\Services\SuperPdp;

use App\Models\Company;
use App\Models\SuperPdpConnection;
use App\Services\SuperPdp\Emission\SandboxEmissionAuthorization;
use App\Services\SuperPdp\Emission\SandboxSellerEvidence;
use Bluerock\SuperPdp\Requests\Companies\GetCompanyMeRequest;
use Bluerock\SuperPdp\Requests\DirectoryEntries\ListDirectoryEntriesRequest;
use Bluerock\SuperPdp\Requests\Sessions\GetSessionMeRequest;
use Bluerock\SuperPdp\SuperPdpConnector;
use Illuminate\Database\Connection;
use RuntimeException;
use Saloon\Http\PendingRequest;
use Saloon\Http\Request;

/** Exact SDK reads shared by independently authorized sandbox callers. */
class SandboxEvidenceReader
{
    public function assertDatabase(Connection $db): void
    {
        if ($db->selectOne('SELECT DATABASE() AS selected_database')->selected_database !== SandboxDatabaseIsolation::DATABASE) {
            throw new SuperPdpScopeMismatch('Sandbox database mismatch.');
        }
    }

    public function connection(int $owner): SuperPdpConnection
    {
        [$connectionId, $provider, $number, $name] = match ($owner) {
            3 => [1, 18172, '000000002', 'Burger Queen'],
            4 => [2, 18171, '000000001', 'Tricatel'],
            default => throw new RuntimeException('Unsupported sandbox company.'),
        };
        $company = Company::whereKey($owner)->where('user_id', $owner)->firstOrFail();
        $connection = $company->superPdpConnection()->sole();
        $connection->assertOAuthContext('sandbox', (string) config('services.superpdp.client_id'), SandboxEmissionAuthorization::API_URL);
        if ($company->company_name !== $name || $connection->id !== $connectionId
            || $connection->superpdp_company_id !== $provider || $connection->directory_identifier !== $number
            || $connection->company_id !== $owner) {
            throw new RuntimeException('Existing OAuth prerequisite unavailable; no refresh permitted.');
        }

        return $connection;
    }

    public function ready(SuperPdpConnection $connection): bool
    {
        return $connection->isConnected() && ! $connection->tokenIsExpired()
            && is_string($connection->access_token) && $connection->access_token !== '';
    }

    public function read(Request $request, SuperPdpConnection $connection, callable $assertScope, ?callable $observe = null): SandboxSellerEvidence
    {
        $path = match ($request::class) {
            GetCompanyMeRequest::class => '/companies/me',
            GetSessionMeRequest::class => '/oauth2_sessions/me',
            ListDirectoryEntriesRequest::class => '/directory_entries',
            default => throw new RuntimeException('Unsupported sandbox evidence request.'),
        };
        $connector = SuperPdpConnector::withToken($connection->access_token, SandboxEmissionAuthorization::ORIGIN);
        $connector->tries = 1;
        $connector->config()->merge(['verify' => true, 'allow_redirects' => false, 'timeout' => 30, 'connect_timeout' => 5]);
        $connector->middleware()->onRequest(function (PendingRequest $pending) use ($path, $request, $assertScope) {
            $assertScope();
            if ($pending->getMethod()->value !== 'GET' || $pending->getUrl() !== SandboxEmissionAuthorization::API_URL.$path
                || $pending->getRequest()::class !== $request::class || $pending->query()->all() !== []) {
                throw new RuntimeException('Collection scope changed before SDK request.');
            }
        });
        $response = $connector->send($request);
        if ($observe !== null) {
            $observe($response);
        }
        $proof = SandboxSellerEvidence::fromResponse($response);
        if ($proof->source !== 'live' || ! $proof->usesAccessToken($connection->access_token)) {
            throw new RuntimeException('Live matching SDK receipt required.');
        }

        return $proof;
    }
}
