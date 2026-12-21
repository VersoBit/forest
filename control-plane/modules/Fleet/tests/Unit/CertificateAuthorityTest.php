<?php

use Carbon\CarbonImmutable;
use Forest\Fleet\Domain\Models\CertificateAuthority;
use Forest\Fleet\Infrastructure\Pki\CertificateAuthorityService;
use Forest\Fleet\Infrastructure\Pki\InvalidCsr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use phpseclib4\Exception\UnexpectedValueException as PhpseclibUnexpectedValueException;
use phpseclib4\Exception\UnsupportedAlgorithmException;
use phpseclib4\File\CSR;
use phpseclib4\File\X509;
use SodiumException;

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

/*
 * Public, neutral CSR fixtures generated once for these tests with phpseclib 4.0.4,
 * OpenSSL 3.5.5, or a one-byte signature algorithm OID change. Private keys were discarded.
 */
function csrFixture(string $name): string
{
    return (string) file_get_contents(__DIR__.'/../Fixtures/'.$name);
}

function csrDerBytes(string $csrPem): string
{
    return (string) base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $csrPem), true);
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
    Log::shouldReceive('warning')->never();

    [$csr] = fleet_csr('x', $algorithm);

    $this->ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');
})->with(['rsa', 'nistp384'])->throws(InvalidCsr::class, 'ECDSA P-256');

it('rejects garbage and tampered CSRs', function () {
    Log::shouldReceive('warning')->never();

    try {
        $this->ca->signAgentCsr('not a csr', 'a', 'o');
        $this->fail('Expected InvalidCsr to be thrown.');
    } catch (InvalidCsr $e) {
        expect($e->getMessage())->toBe('The CSR could not be parsed.')
            ->and($e->getPrevious())->toBeInstanceOf(SodiumException::class);
    }

    $csr = csrFixture('leading-zero-p256-x.csr');
    $der = csrDerBytes($csr);
    $der[strlen($der) - 5] = chr(ord($der[strlen($der) - 5]) ^ 0xFF);
    $tampered = "-----BEGIN CERTIFICATE REQUEST-----\n".chunk_split(base64_encode($der), 64, "\n").'-----END CERTIFICATE REQUEST-----';

    try {
        $this->ca->signAgentCsr($tampered, 'a', 'o');
        $this->fail('Expected InvalidCsr to be thrown.');
    } catch (InvalidCsr $e) {
        expect($e->getMessage())->toBe('The CSR signature is invalid.')
            ->and($e->getPrevious())->toBeNull();
    }
});

it('does not log warnings for malformed CSRs with an unreadable public key', function () {
    Log::shouldReceive('warning')->never();

    $csr = csrFixture('openssl-generated.csr');
    $der = csrDerBytes($csr);
    $ecOid = hex2bin('06072a8648ce3d0201');
    $pos = strpos($der, $ecOid);
    expect($pos)->not->toBeFalse();

    $der[$pos + strlen($ecOid) - 1] = "\x09";
    $unreadable = "-----BEGIN CERTIFICATE REQUEST-----\n".chunk_split(base64_encode($der), 64, "\n").'-----END CERTIFICATE REQUEST-----';

    try {
        $this->ca->signAgentCsr($unreadable, 'a', 'o');
        $this->fail('Expected InvalidCsr to be thrown.');
    } catch (InvalidCsr $e) {
        expect($e->getMessage())->toBe('The CSR could not be parsed.')
            ->and($e->getPrevious())->toBeInstanceOf(PhpseclibUnexpectedValueException::class);
    }
});

it('accepts a saved OpenSSL-generated CSR fixture (same format as Go crypto/x509)', function () {
    $csr = csrFixture('openssl-generated.csr');
    $requestedKey = CSR::load($csr)->getPublicKey();

    $issued = $this->ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');
    $certificate = X509::load($issued->pem);

    expect($certificate->getPublicKey()->toString('PKCS8'))->toBe($requestedKey->toString('PKCS8'))
        ->and(opensslVerify($this->ca->caPem(), $issued->pem, 'sslclient'))->toEndWith('OK');
});

it('accepts CSRs generated live by PHP OpenSSL (same format as Go crypto/x509)', function () {
    $key = openssl_pkey_new([
        'private_key_type' => OPENSSL_KEYTYPE_EC,
        'curve_name' => 'prime256v1',
    ]);
    expect($key)->not->toBeFalse();

    $request = openssl_csr_new([
        'commonName' => 'host',
        'organizationName' => 'forest-agent',
    ], $key, ['digest_alg' => 'sha256']);
    expect($request)->not->toBeFalse();

    expect(openssl_csr_export($request, $csr))->toBeTrue();
    $requestedKey = CSR::load($csr)->getPublicKey();

    $issued = $this->ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');
    $certificate = X509::load($issued->pem);

    expect($certificate->getPublicKey()->toString('PKCS8'))->toBe($requestedKey->toString('PKCS8'))
        ->and(opensslVerify($this->ca->caPem(), $issued->pem, 'sslclient'))->toEndWith('OK');
});

it('accepts valid CSRs with leading-zero P-256 public key coordinates', function (string $fixture, string $coordinate) {
    $csr = csrFixture($fixture);
    $loaded = CSR::load($csr);
    $point = $loaded->getPublicKey()->getEncodedCoordinates();
    $offset = $coordinate === 'x' ? 1 : 33;

    expect(strlen($point))->toBe(65)
        ->and($point[0])->toBe("\4")
        ->and($point[$offset])->toBe("\0")
        ->and($loaded->validateSignature())->toBeTrue();

    $issued = $this->ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');
    $certificate = X509::load($issued->pem);

    expect($certificate->getPublicKey()->toString('PKCS8'))->toBe($loaded->getPublicKey()->toString('PKCS8'))
        ->and(opensslVerify($this->ca->caPem(), $issued->pem, 'sslclient'))->toEndWith('OK');
})->with([
    ['leading-zero-p256-x.csr', 'x'],
    ['leading-zero-p256-y.csr', 'y'],
    ['openssl-leading-zero-p256.csr', 'x'],
]);

it('accepts valid CSRs whose DER signature ends with a 0x00 byte', function (string $fixture) {
    $csr = csrFixture($fixture);

    expect(bin2hex(substr(csrDerBytes($csr), -1)))->toBe('00');

    $loaded = CSR::load($csr);
    expect($loaded->validateSignature())->toBeTrue();

    $issued = $this->ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');
    $certificate = X509::load($issued->pem);

    expect($certificate->getPublicKey()->toString('PKCS8'))->toBe($loaded->getPublicKey()->toString('PKCS8'))
        ->and(opensslVerify($this->ca->caPem(), $issued->pem, 'sslclient'))->toEndWith('OK');
})->with([
    'trailing-zero-signature.csr',
    'openssl-trailing-zero-signature.csr',
]);

it('maps unexpected signature validation failures to a safe invalid CSR and logs a warning', function () {
    Log::spy();
    $csr = csrFixture('unsupported-signature-algorithm.csr');

    try {
        $this->ca->signAgentCsr($csr, '01JAGENT0000000000000000AA', '01JORG00000000000000000000');
        $this->fail('Expected InvalidCsr to be thrown.');
    } catch (InvalidCsr $e) {
        expect($e->getMessage())->toBe('The CSR signature could not be verified.')
            ->and($e->getPrevious())->toBeInstanceOf(UnsupportedAlgorithmException::class)
            ->and($e->getPrevious()->getMessage())->toBe('Signature algorithm unsupported');
    }

    Log::shouldHaveReceived('warning')
        ->once()
        ->with('forest.fleet: CSR signature validation failed unexpectedly', [
            'exception' => UnsupportedAlgorithmException::class,
            'stage' => 'verification',
        ]);
    Log::shouldNotHaveReceived('error');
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
