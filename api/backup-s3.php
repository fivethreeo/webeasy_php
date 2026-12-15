<?php
declare(strict_types=1);

require __DIR__ . '/Application.php';

if (PHP_SAPI !== 'cli') exit(1);

try {
    $local = ($argv[1] ?? '') === '--stdout';
    if (count($argv) !== ($local ? 2 : 1)) throw new RuntimeException('Usage: php api/backup-s3.php [--stdout]');
    $bucket = getenv('WEBEASY_S3_BUCKET') ?: '';
    $prefix = trim(getenv('WEBEASY_S3_PREFIX') ?: 'webeasy/backups', '/');
    $owner = getenv('WEBEASY_S3_BUCKET_OWNER') ?: '';
    if (!$local && (!preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/', $bucket)
        || !preg_match('~\A[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\z~', $prefix) || strlen($prefix) > 900)) {
        throw new RuntimeException('Configure WEBEASY_S3_BUCKET and a valid WEBEASY_S3_PREFIX.');
    }
    if (!$local && $owner !== '' && !preg_match('/\A[0-9]{12}\z/', $owner)) {
        throw new RuntimeException('WEBEASY_S3_BUCKET_OWNER must be an AWS account ID.');
    }

    $store = new Store();
    $revision = $store->revision();
    if ($revision < 1) throw new RuntimeException('Initialize the site before backing up.');
    $snapshot = backup($store, inApp: false);
    $snapshot['accounts'] = $store->query('SELECT a.username, a.role, a.password_hash, i.account_id
        FROM accounts a LEFT JOIN account_ids i ON i.username = a.username ORDER BY a.username')->fetchAll();
    $snapshot['deleted_accounts'] = $store->query('SELECT account_id FROM deleted_accounts ORDER BY account_id')->fetchAll(PDO::FETCH_COLUMN);
    if ($store->revision() !== $revision) throw new RuntimeException('The site changed during backup. Retry the job.');
    $bytes = jsonEncode($snapshot);
    if ($local) {
        if (fwrite(STDOUT, $bytes) !== strlen($bytes)) throw new RuntimeException('Cannot write the complete backup.');
        exit;
    }
    $stream = tmpfile();
    if (!$stream) throw new RuntimeException('Cannot stage the backup.');
    try {
        if (fwrite($stream, $bytes) !== strlen($bytes) || !rewind($stream)) {
            throw new RuntimeException('Cannot stage the complete backup.');
        }
        unset($bytes);
        $key = $prefix . '/' . gmdate('Y/m/d/His') . "-r$revision-" . bin2hex(random_bytes(6)) . '.json';
        require_once __DIR__ . '/vendor/autoload.php';
        $options = [
            'Bucket' => $bucket, 'Key' => $key, 'Body' => $stream, 'ContentType' => 'application/json',
            'ServerSideEncryption' => 'AES256', 'ChecksumAlgorithm' => 'SHA256', 'IfNoneMatch' => '*',
        ];
        if ($owner !== '') $options['ExpectedBucketOwner'] = $owner;
        try {
            $config = [
                'version' => 'latest',
                'ignore_configured_endpoint_urls' => true,
                'scheme' => 'https',
            ];
            $region = getenv('AWS_REGION') ?: getenv('AWS_DEFAULT_REGION');
            if ($region) $config['region'] = $region;
            $s3 = new Aws\S3\S3Client($config);
            $s3->putObject($options);
        } catch (Aws\Exception\AwsException $error) {
            $code = $error->getAwsErrorCode();
            $detail = is_string($code) && preg_match('/\A[A-Za-z0-9]{1,80}\z/', $code) ? " ($code)" : '';
            throw new RuntimeException("S3 upload failed$detail. Check AWS credentials, region, and bucket permissions.");
        } catch (Throwable) {
            throw new RuntimeException('Cannot complete the S3 upload. Check the PHP SDK, AWS credentials, and region.');
        }
        echo "Uploaded s3://$bucket/$key\n";
    } finally { fclose($stream); }
} catch (Throwable $error) {
    $message = $error instanceof PDOException ? 'Cannot read the configured database.' : $error->getMessage();
    fwrite(STDERR, "Webeasy backup: $message\n");
    exit(1);
}
