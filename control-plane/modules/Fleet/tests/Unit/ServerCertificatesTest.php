<?php

use Forest\Fleet\Contracts\ServerCertificates;
use Forest\Fleet\Infrastructure\Pki\CertificateAuthorityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use phpseclib4\File\X509;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->caDir = sys_get_temp_dir().'/forest-ca-'.bin2hex(random_bytes(4));
    config(['fleet.ca_path' => $this->caDir]);
    app()->forgetInstance(CertificateAuthorityService::class);
});

afterEach(function () {
    X509::clearCAStore();
    X509::setTargetValidationDate('now');
    @unlink($this->caDir.'/ca.pem');
    @rmdir($this->caDir);
});

it('issues server certificates from the Forest CA for names and addresses', function () {
    $issued = app(ServerCertificates::class)->issue(['forest-db-01abc', '127.0.0.1', '10.0.0.5', '2001:db8::5'], 30);

    $x509 = X509::load($issued->certificatePem);
    $names = collect($x509->getExtension('id-ce-subjectAltName')['extnValue']->toArray(true))
        ->map(fn (array $name) => $name['dNSName'] ?? $name['iPAddress'] ?? null)->all();

    X509::addCA($issued->caPem);

    expect($names)->toBe(['forest-db-01abc', '127.0.0.1', '10.0.0.5', '2001:db8::5'])
        ->and($x509->validateSignature())->toBeTrue()
        ->and($issued->caPem)->toBe(app(CertificateAuthorityService::class)->caPem())
        ->and($issued->privateKeyPem)->toStartWith('-----BEGIN PRIVATE KEY-----')
        ->and($issued->certificatePem)->toEndWith("-----END CERTIFICATE-----\n")
        ->and($issued->notAfter->getTimestamp())->toBeGreaterThan(now()->addDays(29)->getTimestamp())
        ->and($issued->notAfter->getTimestamp())->toBeLessThan(now()->addDays(31)->getTimestamp());
});

it('refuses to issue a certificate without a hostname', function () {
    app(ServerCertificates::class)->issue(['']);
})->throws(InvalidArgumentException::class);
