<?php

use Carbon\CarbonImmutable;
use Forest\Fleet\Domain\Models\CertificateAuthority;
use Forest\Fleet\Infrastructure\Pki\CertificateAuthorityService;
use Forest\Fleet\Infrastructure\Pki\InvalidCsr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use phpseclib4\File\X509;

require_once __DIR__.'/../Support/helpers.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->caDir = sys_get_temp_dir().'/forest-ca-'.bin2hex(random_bytes(4));
    config(['fleet.ca_path' => $this->caDir]);
    app()->forgetInstance(CertificateAuthorityService::class);
    $this->ca = app(CertificateAuthorityService::class);
});

afterEach(function () {
    X509::clearCAStore();
    X509::setTargetValidationDate('now');
    @unlink($this->caDir.'/ca.pem');
    @rmdir($this->caDir);
});

/**
 * @return list<string>
 */
function certificate_dn_props(X509 $cert, string $prop): array
{
    return array_map('strval', $cert->getSubjectDNProps($prop));
}

function opensslVerify(string $caPem, string $certPem, string $purpose, array $options = []): string
{
    $dir = sys_get_temp_dir().'/forest-verify-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents("{$dir}/ca.pem", $caPem);
    file_put_contents("{$dir}/cert.pem", $certPem);
    $extra = implode(' ', array_map('escapeshellarg', $options));
    $output = (string) shell_exec(sprintf('openssl verify -CAfile %s -purpose %s %s %s 2>&1', escapeshellarg("{$dir}/ca.pem"), $purpose, $extra, escapeshellarg("{$dir}/cert.pem")));
    array_map('unlink', glob("{$dir}/*") ?: []);
    rmdir($dir);

    return trim($output);
}

/*
 * Public throwaway phpseclib 3.0.57 compatibility pair: generated once with phpseclib 3.0.57
 * (EC P-256 key; X509::makeCA(), sign() and PKCS#8 export), not secret test credentials.
 * Pinned validity: 2026-12-19 19:17:22 UTC to 2036-12-20 19:17:22 UTC.
 */
function legacyCaPem(): string
{
    return CertificateAuthorityService::normalizePem((string) file_get_contents(__DIR__.'/../Fixtures/legacy-ca.pem'));
}

function legacyCaKey(): string
{
    $body = (string) preg_replace('/\s+/', '', (string) file_get_contents(__DIR__.'/../Fixtures/legacy-ca.key.b64'));

    return "-----BEGIN PRIVATE KEY-----\n".chunk_split($body, 64, "\n").'-----END PRIVATE KEY-----'."\n";
}

it('creates a self-signed ECDSA P-256 CA once, encrypted at rest, and writes ca.pem', function () {
    $authority = $this->ca->current();

    expect(CertificateAuthority::query()->count())->toBe(1)
        ->and($this->ca->current()->id)->toBe($authority->id)
        ->and(file_get_contents($this->caDir.'/ca.pem'))->toBe($authority->certificate_pem);

    $raw = DB::table('fleet_certificate_authorities')->value('private_key');
    expect($raw)->not->toContain('PRIVATE KEY')
        ->and($authority->private_key)->toContain('PRIVATE KEY');

    $x509 = X509::load($authority->certificate_pem);
    expect($x509->getPublicKey()->getCurve())->toBe('secp256r1')
        ->and($x509->getExtension('id-ce-basicConstraints')['extnValue']->toArray(true))->toMatchArray(['cA' => true])
        ->and(certificate_dn_props($x509, 'id-at-commonName'))->toBe(['Forest Agent CA']);

    expect(opensslVerify($authority->certificate_pem, $authority->certificate_pem, 'any'))->toEndWith('OK');
});

it('rewrites ca.pem when it is missing', function () {
    $pem = $this->ca->caPem();
    unlink($this->caDir.'/ca.pem');

    app()->forgetInstance(CertificateAuthorityService::class);
    app(CertificateAuthorityService::class)->current();

    expect(file_get_contents($this->caDir.'/ca.pem'))->toBe($pem);
});

it('signs an agent CSR as a 90-day clientAuth certificate with CN = agent id', function () {
    [$csr] = fleet_csr('attacker-chosen-cn');

    $issued = $this->ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');

    $x509 = X509::load($issued->pem);
    X509::addCA($this->ca->caPem());

    expect(certificate_dn_props($x509, 'id-at-commonName'))->toBe(['01JAGENT0000000000000000AA'])
        ->and($x509->getExtension('id-ce-extKeyUsage')['extnValue']->toArray(true))->toBe(['id-kp-clientAuth'])
        ->and($x509->getExtension('id-ce-basicConstraints')['extnValue']->toArray(true))->toMatchArray(['cA' => false])
        ->and($issued->fingerprint)->toBe(hash('sha256', CertificateAuthorityService::der($issued->pem)))
        ->and($issued->fingerprint)->toMatch('/^[a-f0-9]{64}$/');

    X509::setTargetValidationDate(now()->addDays(89)->toDateTime());
    expect($x509->validateSignature())->toBeTrue();

    X509::setTargetValidationDate(now()->addDays(91)->toDateTime());
    expect($x509->validateSignature())->toBeFalse();

    expect(opensslVerify($this->ca->caPem(), $issued->pem, 'sslclient'))->toEndWith('OK');
});

it('keeps the CSR public key (the agent private key never leaves the host)', function () {
    [$csr, $key] = fleet_csr();
    $issued = $this->ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');

    $x509 = X509::load($issued->pem);

    expect($x509->getPublicKey()->toString('PKCS8'))->toBe($key->getPublicKey()->toString('PKCS8'));
});

it('rejects CSRs that are not ECDSA P-256', function (string $algorithm) {
    [$csr] = fleet_csr('x', $algorithm);

    $this->ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');
})->with(['rsa', 'nistp384'])->throws(InvalidCsr::class, 'ECDSA P-256');

it('rejects garbage and tampered CSRs', function () {
    expect(fn () => $this->ca->signAgentCsr('not a csr', 'a', 'o'))->toThrow(InvalidCsr::class);

    [$csr] = fleet_csr();
    $der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $csr));
    $der[strlen($der) - 5] = chr(ord($der[strlen($der) - 5]) ^ 0xFF);
    $tampered = "-----BEGIN CERTIFICATE REQUEST-----\n".chunk_split(base64_encode($der), 64, "\n").'-----END CERTIFICATE REQUEST-----';

    expect(fn () => $this->ca->signAgentCsr($tampered, 'a', 'o'))->toThrow(InvalidCsr::class);
});

it('accepts CSRs produced by OpenSSL (same format as Go crypto/x509)', function () {
    $dir = sys_get_temp_dir().'/forest-openssl-'.bin2hex(random_bytes(4));
    mkdir($dir);
    shell_exec(sprintf('openssl ecparam -name prime256v1 -genkey -noout -out %1$s/k.pem 2>/dev/null && openssl req -new -key %1$s/k.pem -subj "/CN=host/O=forest-agent" -out %1$s/r.csr 2>/dev/null', escapeshellarg($dir)));
    $csr = (string) file_get_contents("{$dir}/r.csr");
    array_map('unlink', glob("{$dir}/*") ?: []);
    rmdir($dir);

    $issued = $this->ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');

    expect(opensslVerify($this->ca->caPem(), $issued->pem, 'sslclient'))->toEndWith('OK');
});

it('loads a CA persisted by phpseclib 3 and keeps issuing certificates from it', function () {
    $pem = legacyCaPem();
    $authority = CertificateAuthority::query()->create([
        'name' => 'Forest Agent CA',
        'certificate_pem' => $pem,
        'private_key' => legacyCaKey(),
        'fingerprint' => CertificateAuthorityService::fingerprint($pem),
        'not_before' => CarbonImmutable::parse('2026-12-19 19:17:22 UTC'),
        'not_after' => CarbonImmutable::parse('2036-12-20 19:17:22 UTC'),
        'active' => true,
    ]);

    app()->forgetInstance(CertificateAuthorityService::class);
    $ca = app(CertificateAuthorityService::class);

    expect($ca->current()->id)->toBe($authority->id)
        ->and($ca->caPem())->toBe($pem);

    [$csr] = fleet_csr();
    $issued = $ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');

    expect(opensslVerify($pem, $issued->pem, 'sslclient', ['-no_check_time']))->toEndWith('OK');
});

it('issues serverAuth certificates with SANs for the agent-facing edge', function () {
    ['certificate' => $issued, 'private_key_pem' => $key] = $this->ca->issueServerCertificate(['agents.forest.test', '203.0.113.5', '2001:db8::5']);

    $x509 = X509::load($issued->pem);

    expect($x509->getExtension('id-ce-extKeyUsage')['extnValue']->toArray(true))->toBe(['id-kp-serverAuth'])
        ->and($x509->getExtension('id-ce-subjectAltName')['extnValue']->toArray(true))->toBe([
            ['dNSName' => 'agents.forest.test'],
            ['iPAddress' => '203.0.113.5'],
            ['iPAddress' => '2001:db8::5'],
        ])
        ->and($key)->toContain('PRIVATE KEY');

    expect(opensslVerify($this->ca->caPem(), $issued->pem, 'sslserver', ['-verify_hostname', 'agents.forest.test']))->toEndWith('OK')
        ->and(opensslVerify($this->ca->caPem(), $issued->pem, 'sslserver', ['-verify_ip', '203.0.113.5']))->toEndWith('OK')
        ->and(opensslVerify($this->ca->caPem(), $issued->pem, 'sslserver', ['-verify_ip', '2001:db8::5']))->toEndWith('OK');
});

it('uses unique random serials', function () {
    [$csr] = fleet_csr();
    $serials = collect(range(1, 5))->map(fn () => $this->ca->signAgentCsr($csr, 'a', 'o')->serial);

    expect($serials->unique())->toHaveCount(5);
});
