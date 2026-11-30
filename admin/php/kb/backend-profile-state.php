<?php
/** Backend-only state isolation. Shared WordPress content remains unmodified. */
namespace SmartCloud\WPSuite\AiKit\KnowledgeBase;

if (!defined('ABSPATH')) { exit; }


/** Serializes configuration writes made through both the admin API and Abilities. */
final class KnowledgeSyncConfiguration
{
    public static function revision(string $name): string
    {
        $option = BackendProfileState::optionName($name);
        return hash_hmac('sha256', serialize(array(get_current_blog_id(), $option, get_option($option, null))), wp_salt('auth'));
    }

    public static function write(string $name, ?string $revision, callable $operation): array
    {
        global $wpdb;
        $option = BackendProfileState::optionName($name);
        $lock = 'ai-kit-kb:' . substr(hash('sha256', DB_NAME . ':' . $wpdb->options . ':' . $option), 0, 48);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory locks belong to the current database connection and cannot be cached.
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
            throw new KnowledgeSyncConfigurationConflict('Knowledge Sync configuration is busy. Retry shortly.');
        }
        try {
            wp_cache_delete($option, 'options');
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete('notoptions', 'options');
            if ($revision !== null && !hash_equals(self::revision($name), $revision)) {
                throw new KnowledgeSyncConfigurationConflict('Knowledge Sync configuration changed. Read it again before saving.');
            }
            return $operation();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on the same connection.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}

final class KnowledgeSyncConfigurationConflict extends \RuntimeException {}

final class BackendProfileState
{
    public static function context(): ?array
    {
        $context = function_exists('apply_filters') ? apply_filters('smartcloud_wpsuite_backend_profile_context', null) : null;
        if (!is_array($context) || ($context['enabled'] ?? false) !== true) return null;
        if (!is_int($context['bindingRevision'] ?? null) || $context['bindingRevision'] < 1
            || !in_array($context['id'] ?? '', ['production', 'development'], true)
            || !in_array($context['namespace'] ?? null, ['', 'production', 'development'], true)
            || ($context['namespace'] !== '' && $context['namespace'] !== $context['id'])) {
            throw new \RuntimeException('Invalid backend profile context.');
        }
        if (isset($context['stateNamespace']) && $context['stateNamespace'] !== $context['id'] . '/bindings/' . $context['bindingRevision']) throw new \RuntimeException('Invalid backend state namespace.');
        return $context;
    }

    public static function optionName(string $name): string
    {
        $context = self::context();
        return $context === null || $context['namespace'] === '' ? $name : 'wpsuite-profile/' . ($context['stateNamespace'] ?? $context['id']) . '/' . $name;
    }

    /** Browser form identity includes the selection generation; queued jobs deliberately do not. */
    public static function requestContextJson(): string
    {
        $context = self::context();
        return $context === null ? '' : json_encode(['id' => $context['id'], 'generation' => $context['generation'],
            'bindingRevision' => $context['bindingRevision']], JSON_THROW_ON_ERROR);
    }

    /** Validate deliberate AI Kit actions using the Hub's atomic REST lease. */
    public static function assertClassicMutation(): void
    {
        if (self::context() === null) return;
        // This is a profile binding guard, not the mutation's nonce check; each action verifies its own nonce.
        $rawPayload = $_POST['smartcloud_ai_kit_backend_profile'] ?? $_GET['smartcloud_ai_kit_backend_profile'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Untrusted JSON is normalized and validated immediately below.
        $payload = is_string($rawPayload) ? wp_unslash($rawPayload) : '';
        if ($payload !== sanitize_text_field($payload)) $payload = '';
        $tuple = [];
        if (is_string($payload) && strlen($payload) <= 1024) {
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) $tuple = $decoded;
        }
        $manager = '\\SmartCloud\\WPSuite\\Hub\\BackendProfiles';
        $result = null;
        if (class_exists($manager) && class_exists('\\WP_REST_Request') && is_callable([$manager, 'guardRequest'])) {
            $request = new \WP_REST_Request('POST', '/smartcloud-ai-kit/v1/kb-classic-mutation');
            foreach (['Profile' => 'id', 'Generation' => 'generation', 'Binding-Revision' => 'bindingRevision'] as $suffix => $field) {
                $header = 'X-WPSuite-Backend-' . $suffix;
                $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
                $raw = $_SERVER[$serverKey] ?? $tuple[$field] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve exact binding bytes for fail-closed comparison below.
                $value = is_string($raw) ? wp_unslash($raw) : (is_int($raw) ? (string) $raw : '');
                if (sanitize_text_field($value) !== $value || (is_string($raw) && $raw !== $value)) $value = '';
                $request->set_header($header, $value);
            }
            $result = $manager::guardRequest(null, null, $request);
            if ($result === null) return;
        }
        $message = 'The backend profile changed or is missing. Reload this page before saving.';
        if (function_exists('wp_doing_ajax') && wp_doing_ajax()) wp_send_json_error(['message' => $message, 'code' => 'backend_profile_changed'], 409);
        wp_die(esc_html($message), '', ['response' => 409]);
    }

    public static function tablePrefix(): string
    {
        global $wpdb;
        $context = self::context();
        $suffix = $context === null || $context['namespace'] === '' ? '' : ($context['id'] === 'production' ? 'bp_p_' : 'bp_d_');
        $prefix = $wpdb->prefix . 'smartcloud_ai_kit_' . $suffix . (isset($context['stateNamespace']) ? 'r' . $context['bindingRevision'] . '_' : '');
        if (strlen($prefix . 'kb_sync_release_cursors') > 64) throw new \RuntimeException('Knowledge table prefix exceeds the database limit.');
        return $prefix;
    }

    public static function table(string $suffix): string
    {
        if (!preg_match('/^kb_[a-z_]+$/D', $suffix)) throw new \InvalidArgumentException('Invalid knowledge table.');
        $table = self::tablePrefix() . $suffix;
        if (strlen($table) > 64) throw new \RuntimeException('Knowledge table name exceeds the database limit.');
        return $table;
    }

    public static function fileSuffix(): string
    {
        $context = self::context();
        return $context === null || $context['namespace'] === '' ? '' : '-profile-' . $context['id'] . (isset($context['stateNamespace']) ? '-binding-' . $context['bindingRevision'] : '');
    }

    /** Stable cron identity: switching away/back does not create duplicate schedules. */
    public static function capture(): ?array
    {
        $context = self::context();
        return $context === null ? null : ['id' => $context['id'], 'bindingRevision' => (int) ($context['bindingRevision'] ?? 0)];
    }

    public static function cronArgs(): array
    {
        $context = self::capture();
        return $context === null ? [] : [$context];
    }

    /** Old argless jobs belong to the original state owner, never the active destination. */
    public static function runScheduled(?array $captured, callable $callback): mixed
    {
        $manager = '\\SmartCloud\\WPSuite\\Hub\\BackendProfiles';
        if ($captured === null && self::context() === null) return $callback();
        if (!class_exists($manager) || !is_callable([$manager, 'runWithContext'])) {
            throw new \RuntimeException('Backend profile job context is unavailable.');
        }
        if ($captured === null) {
            if (!is_callable([$manager, 'legacyContext'])) throw new \RuntimeException('Legacy job owner is unavailable.');
            $captured = $manager::legacyContext();
            if (!is_array($captured)) throw new \RuntimeException('Legacy job owner is unavailable.');
        }
        return $manager::runWithContext($captured, $callback);
    }
}
