<?php
/**
 * Cognito-independent site enrollment and signed knowledge-sync transport.
 */

namespace SmartCloud\WPSuite\AiKit\KnowledgeBase;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/backend-profile-state.php';

final class KnowledgeSyncTransportException extends \RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}

interface KnowledgeSyncPrivateKeyStore
{
    public function readCurrent(): ?string;

    public function readPending(): ?string;

    public function writePending(string $private_key): void;

    public function promotePending(?callable $commit = null): void;

    public function discardPending(): void;

    public function deleteAll(): void;
}

final class KnowledgeSyncFilePrivateKeyStore implements KnowledgeSyncPrivateKeyStore
{
    private string $current_path;
    private string $pending_path;

    public function __construct(int $blog_id)
    {
        if (!defined('SMARTCLOUD_AI_KIT_KB_SYNC_KEY_DIRECTORY')) {
            throw new KnowledgeSyncTransportException(
                'key_directory_not_configured',
                'Define SMARTCLOUD_AI_KIT_KB_SYNC_KEY_DIRECTORY before using file key storage.'
            );
        }
        $configured = constant('SMARTCLOUD_AI_KIT_KB_SYNC_KEY_DIRECTORY');
        if (!is_string($configured) || trim($configured) === '') {
            throw new KnowledgeSyncTransportException('invalid_key_directory', 'The configured key directory is invalid.');
        }
        $directory = realpath($configured);
        $webroot = realpath(ABSPATH);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Security-sensitive local PEM storage outside the webroot cannot use FTP-backed WP Filesystem.
        if ($directory === false || !is_dir($directory) || !is_writable($directory)) {
            throw new KnowledgeSyncTransportException('invalid_key_directory', 'The key directory must already exist and be writable.');
        }
        if (
            $webroot !== false &&
            ($directory === $webroot || str_starts_with($directory . DIRECTORY_SEPARATOR, $webroot . DIRECTORY_SEPARATOR))
        ) {
            throw new KnowledgeSyncTransportException('unsafe_key_directory', 'The private-key directory must be outside the WordPress webroot.');
        }
        $base = $directory . DIRECTORY_SEPARATOR . 'knowledge-sync-blog-' . $blog_id . BackendProfileState::fileSuffix();
        $this->current_path = $base . '.pem';
        $this->pending_path = $base . '.pending.pem';
    }

    public function readCurrent(): ?string
    {
        return $this->read($this->current_path);
    }

    public function readPending(): ?string
    {
        return $this->read($this->pending_path);
    }

    public function writePending(string $private_key): void
    {
        $temporary = $this->pending_path . '.' . bin2hex(random_bytes(8)) . '.tmp';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the exact local external-webroot PEM with an exclusive local lock; FTP-backed writes cannot preserve this contract.
        $written = file_put_contents($temporary, $private_key, LOCK_EX);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.WP.AlternativeFunctions.rename_rename -- Same-directory atomic publication with local 0600 permissions is part of the private-key storage contract.
        if ($written !== strlen($private_key) || !chmod($temporary, 0600) || !rename($temporary, $this->pending_path)) {
            if (is_file($temporary)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove only the exact local temporary PEM created by this operation; no filesystem transport or path filters.
                unlink($temporary);
            }
            throw new KnowledgeSyncTransportException('key_write_failed', 'The pending private key could not be stored.');
        }
    }

    public function promotePending(?callable $commit = null): void
    {
        if (!is_file($this->pending_path)) {
            throw new KnowledgeSyncTransportException('key_promotion_failed', 'The enrolled private key could not be promoted.');
        }
        $backup = $this->current_path . '.' . bin2hex(random_bytes(8)) . '.backup';
        $has_current = is_file($this->current_path);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic local rotation must preserve the current PEM for rollback before publishing the pending PEM.
        if ($has_current && !rename($this->current_path, $backup)) {
            throw new KnowledgeSyncTransportException('key_promotion_failed', 'The current private key could not be preserved for rotation.');
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic same-directory replacement is required for concurrent key readers.
        if (!rename($this->pending_path, $this->current_path)) {
            if ($has_current && is_file($backup)) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Restore the exact local PEM backup after a failed atomic promotion.
                rename($backup, $this->current_path);
            }
            throw new KnowledgeSyncTransportException('key_promotion_failed', 'The enrolled private key could not be promoted.');
        }
        try {
            if ($commit !== null) {
                $commit();
            }
        } catch (\Throwable $error) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Restore the exact before-image if local binding publication fails.
            if (!rename($this->current_path, $this->pending_path) || ($has_current && !rename($backup, $this->current_path))) {
                throw new KnowledgeSyncTransportException('key_rollback_failed', 'The previous enrollment could not be restored. Keep both local key files for recovery.');
            }
            throw $error;
        }
        if ($has_current && is_file($backup)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only this rotation's exact local backup after successful promotion.
            unlink($backup);
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Enforce local owner-only PEM permissions, independent of WP Filesystem transport configuration.
        chmod($this->current_path, 0600);
    }

    public function discardPending(): void
    {
        if (is_file($this->pending_path)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete the validated external-webroot local pending PEM, not an FTP-backed site file.
            unlink($this->pending_path);
        }
    }

    public function deleteAll(): void
    {
        foreach (array($this->current_path, $this->pending_path) as $path) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Delete only the two validated local PEM paths for this blog; private paths must not pass through filesystem filters.
            if (is_file($path) && !unlink($path)) {
                throw new KnowledgeSyncTransportException('key_delete_failed', 'The local private key could not be removed.');
            }
        }
    }

    private function read(string $path): ?string
    {
        if (!is_file($path)) {
            return null;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Read only a validated local external-webroot PEM path, never an HTTP URL or remote transport.
        $value = file_get_contents($path);
        if (!is_string($value) || $value === '') {
            throw new KnowledgeSyncTransportException('key_read_failed', 'The private key could not be read.');
        }
        return $value;
    }
}

final class KnowledgeSyncEncryptedOptionPrivateKeyStore implements KnowledgeSyncPrivateKeyStore
{
    private const OPTION_NAME = 'smartcloud_ai_kit_kb_sync_private_keys';

    public function __construct(private readonly int $blog_id)
    {
        if (!extension_loaded('openssl') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            throw new KnowledgeSyncTransportException('encryption_unavailable', 'AES-256-GCM is unavailable on this host.');
        }
        if (!defined('AUTH_KEY') || !defined('SECURE_AUTH_KEY')) {
            throw new KnowledgeSyncTransportException('encryption_key_unavailable', 'WordPress authentication salts are required.');
        }
    }

    public function readCurrent(): ?string
    {
        return $this->decryptSlot('current');
    }

    public function readPending(): ?string
    {
        return $this->decryptSlot('pending');
    }

    public function writePending(string $private_key): void
    {
        $stored = $this->stored();
        $stored['pending'] = $this->encrypt($private_key);
        update_option(BackendProfileState::optionName(self::OPTION_NAME), $stored, false);
    }

    public function promotePending(?callable $commit = null): void
    {
        $stored = $this->stored();
        if (!isset($stored['pending']) || !is_array($stored['pending'])) {
            throw new KnowledgeSyncTransportException('key_promotion_failed', 'No pending private key is available.');
        }
        $previous = $stored;
        $stored['current'] = $stored['pending'];
        unset($stored['pending']);
        update_option(BackendProfileState::optionName(self::OPTION_NAME), $stored, false);
        if ($this->stored() !== $stored) {
            throw new KnowledgeSyncTransportException('key_promotion_failed', 'The enrolled private key could not be promoted.');
        }
        try {
            if ($commit !== null) {
                $commit();
            }
        } catch (\Throwable $error) {
            update_option(BackendProfileState::optionName(self::OPTION_NAME), $previous, false);
            if ($this->stored() !== $previous) {
                throw new KnowledgeSyncTransportException('key_rollback_failed', 'The previous enrollment could not be restored. Keep local key storage for recovery.');
            }
            throw $error;
        }
    }

    public function discardPending(): void
    {
        $stored = $this->stored();
        unset($stored['pending']);
        update_option(BackendProfileState::optionName(self::OPTION_NAME), $stored, false);
    }

    public function deleteAll(): void
    {
        delete_option(BackendProfileState::optionName(self::OPTION_NAME));
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        $stored = get_option(BackendProfileState::optionName(self::OPTION_NAME), array());
        return is_array($stored) ? $stored : array();
    }

    private function decryptSlot(string $slot): ?string
    {
        $stored = $this->stored();
        $payload = $stored[$slot] ?? null;
        if (!is_array($payload)) {
            return null;
        }
        foreach (array('ciphertext', 'iv', 'tag') as $field) {
            if (!isset($payload[$field]) || !is_string($payload[$field])) {
                throw new KnowledgeSyncTransportException('key_decryption_failed', 'The encrypted private-key record is invalid.');
            }
        }
        $plaintext = openssl_decrypt(
            base64_decode($payload['ciphertext'], true) ?: '',
            'aes-256-gcm',
            $this->encryptionKey(),
            OPENSSL_RAW_DATA,
            base64_decode($payload['iv'], true) ?: '',
            base64_decode($payload['tag'], true) ?: '',
            'wpsuite-ai-kit-knowledge-sync-v1' . BackendProfileState::fileSuffix()
        );
        if (!is_string($plaintext) || $plaintext === '') {
            throw new KnowledgeSyncTransportException('key_decryption_failed', 'The private key could not be decrypted.');
        }
        return $plaintext;
    }

    /** @return array{ciphertext:string,iv:string,tag:string} */
    private function encrypt(string $plaintext): array
    {
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            'aes-256-gcm',
            $this->encryptionKey(),
            OPENSSL_RAW_DATA,
            $iv,
            $tag,
            'wpsuite-ai-kit-knowledge-sync-v1' . BackendProfileState::fileSuffix(),
            16
        );
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new KnowledgeSyncTransportException('key_encryption_failed', 'The private key could not be encrypted.');
        }
        return array(
            'ciphertext' => base64_encode($ciphertext),
            'iv' => base64_encode($iv),
            'tag' => base64_encode($tag),
        );
    }

    private function encryptionKey(): string
    {
        return hash_hkdf(
            'sha256',
            (string) constant('AUTH_KEY') . (string) constant('SECURE_AUTH_KEY'),
            32,
            'wpsuite-ai-kit-knowledge-sync-blog-' . $this->blog_id
        );
    }
}

final class KnowledgeSyncPrivateKeyStoreFactory
{
    public function create(string $mode): KnowledgeSyncPrivateKeyStore
    {
        return match ($mode) {
            'file' => new KnowledgeSyncFilePrivateKeyStore(get_current_blog_id()),
            'encrypted-option' => new KnowledgeSyncEncryptedOptionPrivateKeyStore(get_current_blog_id()),
            default => throw new KnowledgeSyncTransportException('key_storage_disabled', 'Knowledge-sync key storage is disabled.'),
        };
    }
}

final class KnowledgeSyncSiteIdentity
{
    /** @return array{workspaceId:string,siteId:string} */
    public function get(): array
    {
        $settings = get_option('smartcloud-wpsuite/site-settings');
        if ($settings === false) {
            $settings = get_option('hub-for-wpsuiteio/site-settings');
        }
        $read = static function (mixed $source, string $name): string {
            $value = is_object($source)
                ? ($source->{$name} ?? '')
                : (is_array($source) ? ($source[$name] ?? '') : '');
            return is_string($value) ? trim($value) : '';
        };
        $workspace_id = $read($settings, 'workspaceId');
        if ($workspace_id === '') {
            $workspace_id = $read($settings, 'accountId');
        }
        $site_id = $read($settings, 'siteId');
        if (!$this->validIdentifier($workspace_id) || !$this->validIdentifier($site_id)) {
            throw new KnowledgeSyncTransportException('site_not_connected', 'Connect this site before knowledge-sync enrollment.');
        }
        return array('workspaceId' => $workspace_id, 'siteId' => $site_id);
    }

    private function validIdentifier(string $value): bool
    {
        return $value !== '' && strlen($value) <= 190 && preg_match('/^[A-Za-z0-9._:-]+$/', $value) === 1;
    }
}

final class KnowledgeSyncSigner
{
    public const PROTOCOL = 'WPSUITE-AIKIT-V1';
    public const ALGORITHM = 'ES256';

    /** @return array{privateKey:string,publicKey:string} */
    public function generateKeyPair(): array
    {
        $resource = openssl_pkey_new(array(
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ));
        if ($resource === false) {
            throw new KnowledgeSyncTransportException('key_generation_failed', 'An ES256 key pair could not be generated.');
        }
        $private_key = '';
        if (!openssl_pkey_export($resource, $private_key)) {
            throw new KnowledgeSyncTransportException('key_generation_failed', 'The ES256 private key could not be exported.');
        }
        $details = openssl_pkey_get_details($resource);
        $public_key = is_array($details) ? ($details['key'] ?? null) : null;
        if (!is_string($public_key) || $public_key === '') {
            throw new KnowledgeSyncTransportException('key_generation_failed', 'The ES256 public key could not be exported.');
        }
        return array('privateKey' => $private_key, 'publicKey' => $public_key);
    }

    public function publicKey(string $private_key): string
    {
        $resource = openssl_pkey_get_private($private_key);
        $details = $resource !== false ? openssl_pkey_get_details($resource) : false;
        $public_key = is_array($details) ? ($details['key'] ?? null) : null;
        if (!is_string($public_key) || $public_key === '') {
            throw new KnowledgeSyncTransportException('invalid_private_key', 'The stored private key is invalid.');
        }
        return $public_key;
    }

    /** @param array<string, string|string[]> $query */
    public function canonicalRequest(
        string $key_id,
        string $method,
        string $path,
        array $query,
        string $content_sha256,
        string $timestamp,
        string $nonce,
        string $idempotency_key
    ): string {
        if (!str_starts_with($path, '/') || str_contains($path, "\n") || str_contains($path, "\r")) {
            throw new KnowledgeSyncTransportException('invalid_canonical_path', 'The signed request path is invalid.');
        }
        return implode("\n", array(
            self::PROTOCOL,
            $key_id,
            strtoupper($method),
            $path,
            $this->canonicalQuery($query),
            strtolower($content_sha256),
            $timestamp,
            $nonce,
            $idempotency_key,
        ));
    }

    public function sign(string $private_key, string $canonical): string
    {
        $signature = '';
        if (!openssl_sign($canonical, $signature, $private_key, OPENSSL_ALGO_SHA256)) {
            throw new KnowledgeSyncTransportException('signature_failed', 'The request could not be signed.');
        }
        return rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /** @param array<string, string|string[]> $query */
    private function canonicalQuery(array $query): string
    {
        $pairs = array();
        foreach ($query as $key => $raw_value) {
            foreach (is_array($raw_value) ? $raw_value : array($raw_value) as $value) {
                $pairs[] = array(rawurlencode((string) $key), rawurlencode((string) $value));
            }
        }
        usort($pairs, static fn(array $left, array $right): int => strcmp($left[0], $right[0]) ?: strcmp($left[1], $right[1]));
        return implode('&', array_map(
            static fn(array $pair): string => $pair[0] . '=' . $pair[1],
            $pairs
        ));
    }
}

final class KnowledgeSyncTransport
{
    private const REGISTRATION_OPTION = 'smartcloud_ai_kit_kb_sync_registration';
    private const CAPABILITY_PATH = '/meta/capabilities';

    public function __construct(
        private readonly KnowledgeSyncSettingsStore $settings,
        private readonly KnowledgeSyncPrivateKeyStoreFactory $key_stores,
        private readonly KnowledgeSyncSiteIdentity $identity,
        private readonly KnowledgeSyncSigner $signer
    ) {
    }

    public static function create(): self
    {
        return new self(
            new KnowledgeSyncSettingsStore(),
            new KnowledgeSyncPrivateKeyStoreFactory(),
            new KnowledgeSyncSiteIdentity(),
            new KnowledgeSyncSigner()
        );
    }

    public function registerHooks(): void
    {
        add_filter(
            'smartcloud_ai_kit_knowledge_sync_transport_available',
            array($this, 'isContentDeliveryAvailable')
        );
        add_filter(
            'smartcloud_ai_kit_knowledge_sync_dispatch_batch',
            array($this, 'dispatchBatch'),
            10,
            3
        );
        add_filter(
            'smartcloud_ai_kit_knowledge_sync_dispatch_vocabulary',
            array($this, 'dispatchVocabulary'),
            10,
            2
        );
    }

    public function isContentDeliveryAvailable(bool $available = false): bool
    {
        if ($available) {
            return true;
        }
        $local = $this->localStatus();
        $version = $local['backendCompatibility']['capabilities']['knowledge.automation'] ?? null;
        return !empty($local['configured']) && !empty($local['enrolled']) && ($local['bindingStatus'] ?? '') === 'bound' && ($local['remoteError'] ?? null) === null && is_int($version) && $version >= 6;
    }

    /**
     * @param mixed $previous
     * @param array<int, array<string, mixed>> $projections
     * @param array<int, string> $reviewed_delete_generations
     * @return array<int, array{status:string,errorCode?:string}>
     */
    public function dispatchBatch(
        mixed $previous,
        array $projections,
        array $reviewed_delete_generations = array()
    ): array
    {
        unset($previous);
        $settings = $this->configuredSettings();
        $this->requireCapability('knowledge.automation', $settings['backendBaseUrl'], 6);
        foreach ($projections as $projection) {
            if (($projection['schemaVersion'] ?? null) === 4) {
                $this->requireCapability('knowledge.commerce-private-articles', $settings['backendBaseUrl']);
            }
            if (($projection['schemaVersion'] ?? null) === 3) {
                // Includes revocation. Never silently downgrade a v3 payload:
                // that would pretend removal succeeded on an unknown backend.
                $this->requireCapability('knowledge.structured-content', $settings['backendBaseUrl']);
                if (($projection['document']['structuredContent']['schemaVersion'] ?? null) === 2) {
                    $this->requireCapability('knowledge.structured-content.document-v2', $settings['backendBaseUrl']);
                }
                if (($projection['document']['structuredContent']['schemaVersion'] ?? null) === 3) {
                    $this->requireCapability('knowledge.structured-content.text-formats', $settings['backendBaseUrl']);
                    $schemas = (array) ($projection['document']['structuredContent']['fieldSchema'] ?? array());
                    foreach ($schemas as $schema) {
                        if (in_array(((array) $schema)['type'] ?? null, array('object', 'array'), true)) {
                            $this->requireCapability('knowledge.structured-content.document-v2', $settings['backendBaseUrl']);
                            break;
                        }
                    }
                }
            }
        }
        $registration = $this->requiredRegistration();
        $items = array();
        foreach ($projections as $outbox_id => $projection) {
            $items[] = array(
                'clientItemId' => (string) $outbox_id,
                'projection' => $projection,
            );
        }
        $body = array(
            'schemaVersion' => 1,
            'items' => $items,
            ...($reviewed_delete_generations !== array()
                ? array('deletionReview' => array(
                    'approvedItems' => (object) $reviewed_delete_generations,
                ))
                : array()),
        );
        $encoded = wp_json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            throw new KnowledgeSyncTransportException('json_encoding_failed', 'The content batch could not be encoded.');
        }
        $response = $this->signedRequest(
            'POST',
            '/automation/kb/content-batches',
            $body,
            $registration,
            $settings['backendBaseUrl'],
            'content-batch-' . hash('sha256', $encoded)
        );
        if (!is_array($response['items'] ?? null)) {
            throw new KnowledgeSyncTransportException('invalid_backend_response', 'The content batch response omitted item results.');
        }
        $results = array();
        foreach ($response['items'] as $item) {
            if (!is_array($item) || !isset($item['clientItemId'], $item['status'])) {
                continue;
            }
            $outbox_id = absint($item['clientItemId']);
            if (!isset($projections[$outbox_id])) {
                continue;
            }
            $results[$outbox_id] = array(
                'status' => (string) $item['status'],
                ...(!empty($item['errorCode'])
                    ? array('errorCode' => sanitize_key((string) $item['errorCode']))
                    : array()),
            );
        }
        return $results;
    }

    /**
     * @param mixed $previous
     * @param array<string, mixed> $input
     * @return array{status:string,changed?:bool,errorCode?:string}
     */
    public function dispatchVocabulary(mixed $previous, array $input): array
    {
        unset($previous);
        $settings = $this->configuredSettings();
        $this->requireCapability('knowledge.automation', $settings['backendBaseUrl'], 4);
        $registration = $this->requiredRegistration();
        $encoded = wp_json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded)) {
            throw new KnowledgeSyncTransportException('json_encoding_failed', 'The WordPress vocabulary input could not be encoded.');
        }
        $response = $this->signedRequest(
            'PUT',
            '/automation/kb/metadata-inputs/wordpress',
            $input,
            $registration,
            $settings['backendBaseUrl'],
            'wordpress-vocabulary-' . hash('sha256', $encoded)
        );
        if (!in_array(($response['status'] ?? ''), array('accepted', 'retry', 'blocked'), true)) {
            throw new KnowledgeSyncTransportException('invalid_backend_response', 'The vocabulary response is invalid.');
        }
        return array(
            'status' => (string) $response['status'],
            ...(isset($response['changed']) ? array('changed' => (bool) $response['changed']) : array()),
            ...(!empty($response['errorCode'])
                ? array('errorCode' => sanitize_key((string) $response['errorCode']))
                : array()),
        );
    }

    /** @return array<string, mixed> */
    public function localStatus(): array
    {
        $settings = $this->settings->get();
        $registration = $this->registration();
        $compatibility = $settings['backendBaseUrl'] === ''
            ? array('status' => 'unconfigured')
            : $this->backendCompatibility($settings['backendBaseUrl']);
        $remote_status = null;
        $remote_error = null;
        if ($registration !== null && $settings['backendBaseUrl'] !== '') {
            try {
                $remote_status = $this->verifyStatus();
            } catch (\Throwable $error) {
                $remote_error = $error->getMessage();
            }
        }
        $resync_required = false;
        if (class_exists(KnowledgeSyncBaselineService::class) && class_exists(KnowledgeSyncPolicyStore::class)) {
            try {
                $fingerprint = KnowledgeSyncBaselineService::serializerFingerprint();
                $baselines = array();
                foreach ((new KnowledgeSyncBaselineRepository())->listAll() as $baseline) {
                    if ((int) ($baseline->blog_id ?? 0) === get_current_blog_id()) {
                        $baselines[(string) ($baseline->post_type ?? '')] = $baseline;
                    }
                }
                foreach ((new KnowledgeSyncPolicyStore())->getAll() as $post_type => $policy) {
                    if (empty($policy['enabled']) || $policy['reviewPolicy'] === 'disabled') {
                        continue;
                    }
                    $baseline = $baselines[$post_type] ?? null;
                    if ($baseline === null || ($baseline->serializer_fingerprint ?? '') !== $fingerprint || ($baseline->status ?? '') !== 'ready') {
                        $resync_required = true;
                        break;
                    }
                }
            } catch (KnowledgeSyncProjectionException $error) {
                $resync_required = true;
            }
        }
        return array(
            'taxonomyPathsSupported' => ($compatibility['status'] ?? '') === 'verified'
                && is_int($compatibility['capabilities']['knowledge.taxonomy-paths'] ?? null)
                && $compatibility['capabilities']['knowledge.taxonomy-paths'] >= 1,
            'commerceKnowledgeAccessSupported' => ($compatibility['status'] ?? '') === 'verified'
                && is_int($compatibility['capabilities']['knowledge.commerce-access'] ?? null)
                && $compatibility['capabilities']['knowledge.commerce-access'] >= 1,
            'commercePrivateArticlesSupported' => ($compatibility['status'] ?? '') === 'verified'
                && is_int($compatibility['capabilities']['knowledge.commerce-private-articles'] ?? null)
                && $compatibility['capabilities']['knowledge.commerce-private-articles'] >= 1,
            'structuredContentSupported' => ($compatibility['status'] ?? '') === 'verified'
                && is_int($compatibility['capabilities']['knowledge.structured-content'] ?? null)
                && $compatibility['capabilities']['knowledge.structured-content'] >= 1,
            'metadataResyncRequired' => $resync_required,
            'configured' => $settings['backendBaseUrl'] !== '' && $settings['keyStorageMode'] !== 'disabled',
            'enrolled' => $registration !== null,
            'bindingStatus' => $registration === null ? 'none' : ($this->bindingError($registration, $settings) === null ? 'bound' : (empty($registration['backendBaseUrl']) ? 'unverified' : 'mismatch')),
            'backendBaseUrl' => $registration['backendBaseUrl'] ?? null,
            'keyId' => $registration['keyId'] ?? null,
            'workspaceId' => $registration['workspaceId'] ?? null,
            'siteId' => $registration['siteId'] ?? null,
            'environment' => $registration['environment'] ?? $settings['environment'],
            'algorithm' => $registration['algorithm'] ?? null,
            'keyStorageMode' => $settings['keyStorageMode'],
            'backendCompatibility' => $compatibility,
            'remoteStatus' => $remote_status,
            'remoteError' => $remote_error,
        );
    }

    /**
     * Discover the backend contract without requiring Cognito or an enrolled
     * site key. Missing endpoints are treated as a legacy backend so features
     * that existed before capability discovery remain usable.
     *
     * @return array<string, mixed>
     */
    public function backendCompatibility(?string $base_url = null): array
    {
        $base_url = rtrim($base_url ?? $this->settings->get()['backendBaseUrl'], '/');
        if ($base_url === '') {
            return array('status' => 'unconfigured');
        }
        $cache_key = 'smartcloud_ai_kit_capabilities_' . hash('sha256', $base_url);
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }

        $response = wp_remote_request($base_url . self::CAPABILITY_PATH, array(
            'method' => 'GET',
            'timeout' => 5,
            'redirection' => 0,
            'headers' => array('Accept' => 'application/json'),
        ));
        if (is_wp_error($response)) {
            return $this->cacheCompatibility($cache_key, array(
                'status' => 'legacy',
                'reason' => 'Capability manifest is unavailable.',
            ));
        }
        $status = wp_remote_retrieve_response_code($response);
        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        if (
            $status < 200 || $status >= 300 ||
            !is_array($decoded) ||
            ($decoded['schemaVersion'] ?? null) !== 1 ||
            ($decoded['product'] ?? null) !== 'smartcloud-ai-kit-backend' ||
            !is_string($decoded['release'] ?? null) ||
            !is_array($decoded['capabilities'] ?? null)
        ) {
            return $this->cacheCompatibility($cache_key, array(
                'status' => 'legacy',
                'reason' => 'Backend does not advertise a supported capability manifest.',
            ));
        }

        return $this->cacheCompatibility($cache_key, array(
            'status' => 'verified',
            'release' => $decoded['release'],
            'apiSchemaVersion' => is_int($decoded['apiSchemaVersion'] ?? null)
                ? $decoded['apiSchemaVersion']
                : null,
            'capabilities' => $decoded['capabilities'],
        ));
    }

    private function cacheCompatibility(string $key, array $value): array
    {
        set_transient($key, $value, 60);
        return $value;
    }

    public function supportsTaxonomyPaths(): bool
    {
        $compatibility = $this->backendCompatibility();
        $version = $compatibility['capabilities']['knowledge.taxonomy-paths'] ?? null;
        return ($compatibility['status'] ?? '') === 'verified' && is_int($version) && $version >= 1;
    }

    public function supportsCommerceKnowledgeAccess(): bool
    {
        $compatibility = $this->backendCompatibility();
        $version = $compatibility['capabilities']['knowledge.commerce-access'] ?? null;
        return ($compatibility['status'] ?? '') === 'verified' && is_int($version) && $version >= 1;
    }

    public function supportsCommercePrivateArticles(): bool
    {
        $compatibility = $this->backendCompatibility();
        $version = $compatibility['capabilities']['knowledge.commerce-private-articles'] ?? null;
        return ($compatibility['status'] ?? '') === 'verified' && is_int($version) && $version >= 1;
    }

    public function supportsStructuredContent(): bool
    {
        $compatibility = $this->backendCompatibility();
        $version = $compatibility['capabilities']['knowledge.structured-content'] ?? null;
        return ($compatibility['status'] ?? '') === 'verified' && is_int($version) && $version >= 1;
    }

    public function supportsStructuredContentDocument(): bool
    {
        $compatibility = $this->backendCompatibility();
        $version = $compatibility['capabilities']['knowledge.structured-content.document-v2'] ?? null;
        return $this->supportsStructuredContent() && is_int($version) && $version >= 1;
    }

    public function supportsStructuredContentTextFormats(): bool
    {
        $compatibility = $this->backendCompatibility();
        $version = $compatibility['capabilities']['knowledge.structured-content.text-formats'] ?? null;
        return $this->supportsStructuredContent() && is_int($version) && $version >= 1;
    }

    /** @return array<string, mixed> */
    public function enroll(string $pairing_code, ?array $replacement = null): array
    {
        return $this->withEnrollmentLock(fn(): array => $this->enrollLocked($pairing_code, $replacement));
    }

    private function enrollLocked(string $pairing_code, ?array $replacement): array
    {
        $previous_registration = $this->registration();
        $previous_settings = $this->settings->get();
        $previous_raw_settings = get_option(BackendProfileState::optionName(KnowledgeSyncSettingsStore::OPTION_NAME), null);
        $settings = $this->configuredSettings();
        $identity = $this->identity->get();
        if ($previous_registration !== null) {
            if ($replacement === null || !is_string($replacement['expectedKeyId'] ?? null) || !hash_equals((string) ($previous_registration['keyId'] ?? ''), $replacement['expectedKeyId'])) {
                throw new KnowledgeSyncTransportException('already_enrolled', 'Confirm pairing the selected backend before replacing the existing local enrollment.');
            }
            if (($replacement['workspaceId'] ?? null) !== $identity['workspaceId'] || ($replacement['siteId'] ?? null) !== $identity['siteId'] || !is_string($replacement['backendBaseUrl'] ?? null) || !is_string($replacement['environment'] ?? null)) {
                throw new KnowledgeSyncTransportException('enrollment_identity_mismatch', 'The requested enrollment does not match the selected site.');
            }
            $settings = $this->settings->enrollmentSettings($replacement['backendBaseUrl'], $replacement['environment']);
        } elseif ($replacement !== null) {
            throw new KnowledgeSyncTransportException('enrollment_changed', 'The local enrollment changed. Refresh before pairing again.');
        }
        $this->requireCapability('knowledge.automation', $settings['backendBaseUrl']);
        $pairing_code = trim($pairing_code);
        if ($pairing_code === '' || strlen($pairing_code) > 128) {
            throw new KnowledgeSyncTransportException('invalid_pairing_code', 'The pairing code is invalid.');
        }
        $store = $this->key_stores->create($settings['keyStorageMode']);
        $pair = $this->signer->generateKeyPair();
        $store->writePending($pair['privateKey']);
        try {
            $response = $this->request(
                'POST',
                '/automation/kb/enroll',
                array(
                    'pairingCode' => $pairing_code,
                    'publicKey' => $pair['publicKey'],
                    'algorithm' => KnowledgeSyncSigner::ALGORITHM,
                    'workspaceId' => $identity['workspaceId'],
                    'siteId' => $identity['siteId'],
                    'environment' => $settings['environment'],
                ),
                null,
                null,
                $settings['backendBaseUrl']
            );
            foreach (array('keyId', 'workspaceId', 'siteId', 'environment', 'algorithm') as $field) {
                if (!isset($response[$field]) || !is_string($response[$field]) || $response[$field] === '') {
                    throw new KnowledgeSyncTransportException('invalid_enrollment_response', 'The enrollment response is incomplete.');
                }
            }
            if (
                $response['workspaceId'] !== $identity['workspaceId'] ||
                $response['siteId'] !== $identity['siteId'] ||
                $response['environment'] !== $settings['environment'] ||
                $response['algorithm'] !== KnowledgeSyncSigner::ALGORITHM
            ) {
                throw new KnowledgeSyncTransportException('enrollment_identity_mismatch', 'The enrollment response identity does not match this site.');
            }
            $registration = array(
                'keyId' => $response['keyId'],
                'backendBaseUrl' => $settings['backendBaseUrl'],
                'keyStorageMode' => $settings['keyStorageMode'],
                'workspaceId' => $response['workspaceId'],
                'siteId' => $response['siteId'],
                'environment' => $response['environment'],
                'algorithm' => $response['algorithm'],
                'allowedScopes' => is_array($response['allowedScopes'] ?? null) ? $response['allowedScopes'] : array(),
                'producerPrefix' => is_string($response['producerPrefix'] ?? null) ? $response['producerPrefix'] : '',
                'enrolledGmt' => gmdate('c'),
            );
            if ($this->registration() !== $previous_registration || $this->settings->get() !== $previous_settings || $this->identity->get() !== $identity) {
                throw new KnowledgeSyncTransportException('enrollment_changed', 'The local connection changed while pairing. Refresh before trying again.');
            }
            $store->promotePending(function () use ($registration, $settings, $previous_registration, $previous_raw_settings): void {
                try {
                    update_option(BackendProfileState::optionName(self::REGISTRATION_OPTION), $registration, false);
                    if ($this->registration() !== $registration) {
                        throw new KnowledgeSyncTransportException('enrollment_commit_failed', 'The new enrollment could not be stored.');
                    }
                    try {
                        $this->settings->save($settings);
                    } catch (KnowledgeSyncConfigurationConflict $error) {
                        throw new KnowledgeSyncTransportException('enrollment_commit_failed', 'The new enrollment settings could not be stored.');
                    }
                    if ($this->settings->get() !== $settings) {
                        throw new KnowledgeSyncTransportException('enrollment_commit_failed', 'The new enrollment settings could not be stored.');
                    }
                } catch (\Throwable $error) {
                    if ($this->registration() === $registration) {
                        if ($previous_registration === null) {
                            delete_option(BackendProfileState::optionName(self::REGISTRATION_OPTION));
                        } else {
                            update_option(BackendProfileState::optionName(self::REGISTRATION_OPTION), $previous_registration, false);
                        }
                    }
                    // Only the exact candidate settings are ours to reverse.
                    if ($this->settings->get() === $settings) {
                        if ($previous_raw_settings === null) {
                            delete_option(BackendProfileState::optionName(KnowledgeSyncSettingsStore::OPTION_NAME));
                        } else {
                            update_option(BackendProfileState::optionName(KnowledgeSyncSettingsStore::OPTION_NAME), $previous_raw_settings, false);
                        }
                    }
                    throw $error;
                }
            });
            // The local fingerprint belongs to the previously enrolled remote
            // producer (if any). Force the first runner pass to establish the
            // WordPress vocabulary on this newly enrolled backend.
            KnowledgeSyncVocabularyService::invalidate();
            return $registration;
        } catch (\Throwable $error) {
            if (!($error instanceof KnowledgeSyncTransportException && $error->errorCode === 'key_rollback_failed')) {
                $store->discardPending();
            }
            throw $error;
        }
    }

    /** @return array<string, mixed> */
    public function verifyStatus(?string $page_token = null, int $limit = 25, bool $adopt_binding = false): array
    {
        if ($adopt_binding) {
            return $this->withEnrollmentLock(fn(): array => $this->verifyStatusLocked($page_token, $limit, true));
        }
        return $this->verifyStatusLocked($page_token, $limit, false);
    }

    private function verifyStatusLocked(?string $page_token, int $limit, bool $adopt_binding): array
    {
        $settings = $this->configuredSettings();
        $registration = $this->requiredRegistration($adopt_binding);
        $this->requireCapability('knowledge.automation', $settings['backendBaseUrl']);
        $query = array('limit' => (string) max(1, min(100, $limit)));
        if (is_string($page_token) && $page_token !== '') {
            $query['pageToken'] = $page_token;
        }
        $response = $this->signedRequest(
            'GET',
            '/automation/kb/status',
            array(),
            $registration,
            $settings['backendBaseUrl'],
            null,
            $query,
            $adopt_binding
        );
        foreach (array('keyId', 'workspaceId', 'siteId', 'environment') as $field) {
            if (($response[$field] ?? null) !== ($registration[$field] ?? null)) {
                throw new KnowledgeSyncTransportException('enrollment_identity_mismatch', 'The remote enrollment does not match the selected local connection.');
            }
        }
        if ($adopt_binding && empty($registration['backendBaseUrl'])) {
            if ($this->registration() !== $registration || $this->settings->get() !== $settings || $this->bindingError($registration, $settings) !== 'enrollment_backend_unverified') {
                throw new KnowledgeSyncTransportException('enrollment_changed', 'The local enrollment changed during verification. Refresh before trying again.');
            }
            $registration['backendBaseUrl'] = $settings['backendBaseUrl'];
            $registration['keyStorageMode'] = $settings['keyStorageMode'];
            update_option(BackendProfileState::optionName(self::REGISTRATION_OPTION), $registration, false);
            if ($this->registration() !== $registration) {
                throw new KnowledgeSyncTransportException('enrollment_commit_failed', 'The verified enrollment binding could not be stored.');
            }
        }
        return $response;
    }

    /** @return array<string, mixed> */
    public function rotate(int $overlap_seconds = 300): array
    {
        return $this->withEnrollmentLock(fn(): array => $this->rotateLocked($overlap_seconds));
    }

    private function rotateLocked(int $overlap_seconds = 300): array
    {
        $settings = $this->configuredSettings();
        $registration = $this->requiredRegistration();
        $this->requireCapability('knowledge.automation', $settings['backendBaseUrl']);
        $store = $this->key_stores->create($settings['keyStorageMode']);
        $pair = $this->signer->generateKeyPair();
        $store->writePending($pair['privateKey']);
        try {
            $response = $this->signedRequest(
                'POST',
                '/automation/kb/keys/rotate',
                array(
                    'publicKey' => $pair['publicKey'],
                    'algorithm' => KnowledgeSyncSigner::ALGORITHM,
                    'overlapSeconds' => max(0, min(900, $overlap_seconds)),
                    'workspaceId' => $registration['workspaceId'],
                    'siteId' => $registration['siteId'],
                    'environment' => $registration['environment'],
                ),
                $registration,
                $settings['backendBaseUrl']
            );
            $next_key_id = $response['keyId'] ?? null;
            if (!is_string($next_key_id) || $next_key_id === '') {
                throw new KnowledgeSyncTransportException('invalid_rotation_response', 'The rotation response is incomplete.');
            }
            $store->promotePending();
            $registration['keyId'] = $next_key_id;
            $registration['rotatedGmt'] = gmdate('c');
            update_option(BackendProfileState::optionName(self::REGISTRATION_OPTION), $registration, false);
            return $registration;
        } catch (\Throwable $error) {
            $store->discardPending();
            throw $error;
        }
    }

    /** @return array<string, mixed> */
    public function revoke(): array
    {
        return $this->withEnrollmentLock(fn(): array => $this->revokeLocked());
    }

    private function revokeLocked(): array
    {
        $settings = $this->configuredSettings();
        $registration = $this->requiredRegistration();
        $this->requireCapability('knowledge.automation', $settings['backendBaseUrl']);
        $response = $this->signedRequest(
            'POST',
            '/automation/kb/keys/revoke',
            array(),
            $registration,
            $settings['backendBaseUrl']
        );
        if (($response['status'] ?? null) !== 'revoked') {
            throw new KnowledgeSyncTransportException('invalid_revocation_response', 'The site-key revocation response is invalid.');
        }
        $store = $this->key_stores->create($settings['keyStorageMode']);
        $store->deleteAll();
        delete_option(BackendProfileState::optionName(self::REGISTRATION_OPTION));
        return $response;
    }

    /** @param array<string, mixed> $body
     *  @param array<string, mixed> $registration
     *  @return array<string, mixed>
     */
    private function signedRequest(
        string $method,
        string $path,
        array $body,
        array $registration,
        string $base_url,
        ?string $logical_idempotency_key = null,
        array $query = array(),
        bool $allow_unbound = false
    ): array
    {
        if ($this->requiredRegistration($allow_unbound) !== $registration) {
            throw new KnowledgeSyncTransportException('enrollment_changed', 'The local enrollment changed. Refresh before trying again.');
        }
        $store = $this->key_stores->create($this->settings->get()['keyStorageMode']);
        $private_key = $store->readCurrent();
        if ($private_key === null) {
            throw new KnowledgeSyncTransportException('private_key_missing', 'The enrolled private key is missing.');
        }
        $json = $body === array() ? '' : wp_json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new KnowledgeSyncTransportException('json_encoding_failed', 'The signed request body could not be encoded.');
        }
        $timestamp = (string) time();
        $nonce = str_replace('-', '', wp_generate_uuid4());
        $idempotency_key = $logical_idempotency_key ?? 'kb-' . str_replace('-', '', wp_generate_uuid4());
        $content_hash = hash('sha256', $json);
        $canonical = $this->signer->canonicalRequest(
            (string) $registration['keyId'],
            $method,
            $path,
            $query,
            $content_hash,
            $timestamp,
            $nonce,
            $idempotency_key
        );
        $headers = array(
            'X-WPSuite-Key-Id' => (string) $registration['keyId'],
            'X-WPSuite-Timestamp' => $timestamp,
            'X-WPSuite-Nonce' => $nonce,
            'X-WPSuite-Content-SHA256' => $content_hash,
            'X-WPSuite-Signature' => $this->signer->sign($private_key, $canonical),
            'Idempotency-Key' => $idempotency_key,
        );
        return $this->request($method, $path, $body, $json, $headers, $base_url, $query);
    }

    /** @param array<string, mixed> $body
     *  @param array<string, string>|null $headers
     *  @return array<string, mixed>
     */
    private function request(
        string $method,
        string $path,
        array $body,
        ?string $encoded_body,
        ?array $headers,
        string $base_url,
        array $query = array()
    ): array {
        $json = $encoded_body;
        if ($json === null) {
            $json = wp_json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (!is_string($json)) {
            throw new KnowledgeSyncTransportException('json_encoding_failed', 'The request body could not be encoded.');
        }
        $request_headers = array_merge(array(
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ), $headers ?? array());
        $url = $base_url . $path;
        if ($query !== array()) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $response = wp_remote_request($url, array(
            'method' => $method,
            'timeout' => 20,
            'redirection' => 0,
            'headers' => $request_headers,
            'body' => $json,
        ));
        if (is_wp_error($response)) {
            throw new KnowledgeSyncTransportException('transport_unavailable', 'The knowledge-sync backend could not be reached.');
        }
        $status = wp_remote_retrieve_response_code($response);
        $response_body = wp_remote_retrieve_body($response);
        $decoded = json_decode($response_body, true);
        if (!is_array($decoded)) {
            throw new KnowledgeSyncTransportException('invalid_backend_response', 'The knowledge-sync backend returned invalid JSON.');
        }
        if ($status === 401 || $status === 403) {
            throw new KnowledgeSyncTransportException(
                'backend_authentication_failed',
                'The Knowledge Sync backend did not accept this connection. Check the selected backend, workspace, site and environment. Verify a matching enrollment or explicitly pair the selected backend. The existing local enrollment and private key have been retained.'
            );
        }
        if ($status < 200 || $status >= 300) {
            $code = isset($decoded['code']) && is_string($decoded['code'])
                ? sanitize_key($decoded['code'])
                : 'backend_rejected';
            if ($code === 'commerce_policy_binding_mismatch') {
                throw new KnowledgeSyncTransportException(
                    'commerce_policy_binding_mismatch',
                    esc_html__('The AI Kit backend is configured for a different Commerce site. Review the Cloud Deployment and site binding before pairing again.', 'smartcloud-ai-kit')
                );
            }
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is a machine-readable exception code normalized with sanitize_key above, not rendered HTML.
            throw new KnowledgeSyncTransportException($code, 'The knowledge-sync backend rejected the request.');
        }
        return $decoded;
    }

    /** @return array{backendBaseUrl:string,keyStorageMode:string,environment:string,includeSubsites:bool,baselinePageSize:int,transportBatchSize:int,syncIntervalMinutes:int,publicReleaseGate:string} */
    private function configuredSettings(): array
    {
        $settings = $this->settings->get();
        if ($settings['backendBaseUrl'] === '') {
            throw new KnowledgeSyncTransportException('backend_not_configured', 'Configure the knowledge-sync backend URL first.');
        }
        if ($settings['keyStorageMode'] === 'disabled') {
            throw new KnowledgeSyncTransportException('key_storage_disabled', 'Choose a private-key storage mode first.');
        }
        return $settings;
    }

    private function requireCapability(string $capability, string $base_url, int $minimum_version = 1): void
    {
        $compatibility = $this->backendCompatibility($base_url);
        $version = $compatibility['capabilities'][$capability] ?? null;
        if (($compatibility['status'] ?? '') !== 'verified' || !is_int($version) || $version < $minimum_version) {
            throw new KnowledgeSyncTransportException(
                'backend_capability_unavailable',
                'The configured AI Kit backend does not support the required capability.'
            );
        }
    }

    /** @return array<string, mixed>|null */
    private function registration(): ?array
    {
        $registration = get_option(BackendProfileState::optionName(self::REGISTRATION_OPTION), null);
        return is_array($registration) ? $registration : null;
    }

    /** @return array<string, mixed> */
    private function requiredRegistration(bool $allow_unbound = false): array
    {
        $registration = $this->registration();
        if ($registration === null || empty($registration['keyId'])) {
            throw new KnowledgeSyncTransportException('site_not_enrolled', 'Enroll this site before using signed transport.');
        }
        $error = $this->bindingError($registration, $this->settings->get());
        if ($error !== null && !($allow_unbound && $error === 'enrollment_backend_unverified')) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Internal error code is not HTML output; response rendering escapes it at the boundary.
            throw new KnowledgeSyncTransportException($error, 'The saved Knowledge Sync enrollment does not match the selected backend or site. Verify the original connection or explicitly pair the selected backend.');
        }
        return $registration;
    }

    private function bindingError(array $registration, array $settings): ?string
    {
        try {
            $identity = $this->identity->get();
        } catch (\Throwable $error) {
            return 'enrollment_identity_mismatch';
        }
        if (($registration['workspaceId'] ?? null) !== $identity['workspaceId'] || ($registration['siteId'] ?? null) !== $identity['siteId'] || ($registration['environment'] ?? null) !== $settings['environment'] || (isset($registration['keyStorageMode']) && $registration['keyStorageMode'] !== $settings['keyStorageMode'])) {
            return 'enrollment_identity_mismatch';
        }
        if (empty($registration['backendBaseUrl'])) {
            return 'enrollment_backend_unverified';
        }
        return $registration['backendBaseUrl'] !== $settings['backendBaseUrl'] ? 'enrollment_backend_mismatch' : null;
    }

    private function withEnrollmentLock(callable $operation): array
    {
        $lock = new KnowledgeSyncRunnerLock();
        $token = $lock->acquire(120);
        if ($token === null) {
            throw new KnowledgeSyncTransportException('enrollment_busy', 'Knowledge Sync is busy. Retry after the current operation finishes.');
        }
        try {
            return $operation();
        } finally {
            $lock->release($token);
        }
    }
}
