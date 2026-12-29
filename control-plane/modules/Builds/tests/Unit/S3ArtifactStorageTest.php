<?php

use Forest\Builds\Infrastructure\Artifacts\S3ArtifactStorage;
use Forest\Kernel\Support\Aws\SigV4Signer;
use Illuminate\Http\Client\Factory as HttpFactory;

function s3ArtifactStorage(string $endpoint, bool $pathStyle = true): S3ArtifactStorage
{
    return new S3ArtifactStorage(
        new SigV4Signer('AKIDEXAMPLE', 'secret-key', 'us-east-1'),
        new HttpFactory,
        $endpoint,
        'forest-artifacts',
        'artifacts',
        $pathStyle,
    );
}

function presignedDate(string $url): DateTimeImmutable
{
    foreach (explode('&', (string) parse_url($url, PHP_URL_QUERY)) as $pair) {
        [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');

        if (rawurldecode($key) === 'X-Amz-Date') {
            return DateTimeImmutable::createFromFormat('Ymd\THis\Z', rawurldecode($value), new DateTimeZone('UTC'));
        }
    }

    throw new RuntimeException('No X-Amz-Date in presigned URL.');
}

it('strips default ports when signing presigned artifact URLs', function (string $endpoint, bool $pathStyle, string $expectedUrl) {
    $storage = s3ArtifactStorage($endpoint, $pathStyle);
    $url = $storage->downloadUrl('site/build/app.tar.gz', 600);

    $expected = (new SigV4Signer('AKIDEXAMPLE', 'secret-key', 'us-east-1'))
        ->presign('GET', $expectedUrl, 600, presignedDate($url));

    expect($url)->toBe($expected)
        ->and(parse_url($url, PHP_URL_HOST))->toBe(parse_url($expectedUrl, PHP_URL_HOST))
        ->and(parse_url($url, PHP_URL_PORT))->toBeNull()
        ->and($storage->uploadTarget('site/build/app.tar.gz', 600)['url'])
        ->toStartWith($expectedUrl.'?')
        ->not->toContain(':443')
        ->not->toContain(':80');
})->with([
    'https default port, path style' => ['https://s3.us-east-1.amazonaws.com:443', true, 'https://s3.us-east-1.amazonaws.com/forest-artifacts/artifacts/site/build/app.tar.gz'],
    'https default port, virtual-hosted' => ['https://s3.us-east-1.amazonaws.com:443', false, 'https://forest-artifacts.s3.us-east-1.amazonaws.com/artifacts/site/build/app.tar.gz'],
    'http default port, path style' => ['http://minio.internal:80', true, 'http://minio.internal/forest-artifacts/artifacts/site/build/app.tar.gz'],
    'http default port, virtual-hosted' => ['http://minio.internal:80', false, 'http://forest-artifacts.minio.internal/artifacts/site/build/app.tar.gz'],
]);

it('keeps non-default ports when signing presigned artifact URLs', function () {
    $storage = s3ArtifactStorage('https://minio.internal:9000');
    $url = $storage->downloadUrl('site/build/app.tar.gz', 600);

    $expected = (new SigV4Signer('AKIDEXAMPLE', 'secret-key', 'us-east-1'))
        ->presign('GET', 'https://minio.internal:9000/forest-artifacts/artifacts/site/build/app.tar.gz', 600, presignedDate($url));

    expect($url)->toBe($expected)
        ->and(parse_url($url, PHP_URL_PORT))->toBe(9000);
});

it('presigns existing query parameters and session tokens cleanly', function () {
    $signer = new SigV4Signer('AKIDEXAMPLE', 'secret-key', 'us-east-1', 's3', 'session/token+with=chars');

    $url = $signer->presign(
        'GET',
        'https://bucket.s3.amazonaws.com/key?versionId=abc&part=2',
        300,
        new DateTimeImmutable('2013-05-24T00:00:00Z'),
    );

    expect($url)->toBe(
        'https://bucket.s3.amazonaws.com/key'
        .'?X-Amz-Algorithm=AWS4-HMAC-SHA256'
        .'&X-Amz-Credential=AKIDEXAMPLE%2F20130524%2Fus-east-1%2Fs3%2Faws4_request'
        .'&X-Amz-Date=20130524T000000Z'
        .'&X-Amz-Expires=300'
        .'&X-Amz-Security-Token=session%2Ftoken%2Bwith%3Dchars'
        .'&X-Amz-SignedHeaders=host'
        .'&part=2'
        .'&versionId=abc'
        .'&X-Amz-Signature=7da78802b5bfba2e0e049108dd6c5158e60ad518e1485b22c45cee1eb6eb3348'
    );
});
