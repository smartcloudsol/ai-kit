<?php
/**
 * SmartCloud AI-Kit native WordPress Abilities API provider.
 *
 * @package smartcloud-ai-kit
 */

namespace SmartCloud\WPSuite\AiKit\Abilities;

use SmartCloud\WPSuite\Hub\Abilities\Product_Provider_Base;
use SmartCloud\AgentComposer\Security\ActorIdentity;
use SmartCloud\AgentComposer\Security\ConfigurationReview;
use SmartCloud\WPSuite\AiKit\AnswersSettings;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\BackendProfileState;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncConfiguration;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncConfigurationConflict;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPolicyStore;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncSettingsStore;
use SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncStructuredContent;
use WP_Error;

if (!defined('ABSPATH')) {
    exit;
}
$smartcloud_ai_kit_profile_state_file = dirname(__DIR__) . '/admin/kb/backend-profile-state.php';
if (!is_file($smartcloud_ai_kit_profile_state_file)) $smartcloud_ai_kit_profile_state_file = dirname(__DIR__) . '/admin/php/kb/backend-profile-state.php';
require_once $smartcloud_ai_kit_profile_state_file;
unset($smartcloud_ai_kit_profile_state_file);

final class Provider extends Product_Provider_Base
{
    private const REACT_FALLBACK_BLOCK = 'wpsuite/react-fallback';
    private const EXPLAIN_SYNC_POST = 'explain-knowledge-sync-post';
    private const REVIEW_PRESENTATION = 'review-chatbot-presentation';
    private const PROPOSE_PRESENTATION = 'request-chatbot-presentation-approval';
    private const SYNC_ADMIN = array(
        'get-knowledge-sync-config', 'get-knowledge-sync-policy', 'get-knowledge-sync-status',
        'list-knowledge-metadata', 'get-knowledge-metadata-diff', 'update-knowledge-sync-settings',
        'update-knowledge-sync-policy', 'request-knowledge-sync',
        self::REVIEW_PRESENTATION,
    );

    /** @var string[] */
    private array $components = array('feature', 'doc-search', 'kb-section');

    /** @var string[] */
    private array $blocks = array(
        'smartcloud-ai-kit/feature',
        'smartcloud-ai-kit/doc-search',
        'smartcloud-ai-kit/kb-section',
    );

    private string $plugin_path;

    public function __construct()
    {
        $this->plugin_path = defined('SMARTCLOUD_AI_KIT_PATH') ? SMARTCLOUD_AI_KIT_PATH : dirname(__DIR__) . '/';

        parent::__construct(
            'smartcloud-ai-kit',
            'SmartCloud AI-Kit',
            'smartcloud-ai-kit',
            'smartcloud-ai-kit',
            '1.0.0',
            defined('SMARTCLOUD_AI_KIT_VERSION') ? SMARTCLOUD_AI_KIT_VERSION : '',
            'smartcloud-ai-kit',
            array('smartcloud-ai-kit/')
        );
    }

    public function bootstrap(): void
    {
        parent::bootstrap();
        add_filter('wp_register_ability_args', array($this, 'knowledge_sync_ability_permissions'), 10, 2);
        add_filter('smartcloud_agent_composer_mcp_external_ability_capability', array($this, 'knowledge_sync_mcp_capability'), 10, 2);
        add_filter('smartcloud_agent_composer_mcp_operation_permission', array($this, 'knowledge_permission'), 10, 2);
        if (class_exists(ConfigurationReview::class)) {
            ConfigurationReview::register('wpsuite_review_chatbot_presentation', __('Review chatbot presentation', 'smartcloud-ai-kit'),
                __('Save chatbot settings', 'smartcloud-ai-kit'), function (array $candidate) {
                    $this->load_answers_settings();
                    return AnswersSettings::savePresentation($candidate);
                });
        }
    }

    public function knowledge_sync_ability_permissions(array $args, string $name): array
    {
        if ($name === 'smartcloud-ai-kit/' . self::EXPLAIN_SYNC_POST) {
            $args['permission_callback'] = array($this, 'can_explain_knowledge_sync_post');
        } elseif ($name === 'smartcloud-ai-kit/' . self::PROPOSE_PRESENTATION) {
            $args['permission_callback'] = static fn(): bool => ConfigurationReview::can_request('ai-kit.presentation.propose');
        } elseif (str_starts_with($name, 'smartcloud-ai-kit/') && in_array(substr($name, strlen('smartcloud-ai-kit/')), self::SYNC_ADMIN, true)) {
            $permission = $this->knowledge_permission('', str_replace('/', '-', $name));
            $args['permission_callback'] = fn(mixed $input = null): bool => $this->can_manage_knowledge_sync($input, $permission);
        }
        return $args;
    }

    public function knowledge_sync_mcp_capability(mixed $capability, string $name): mixed
    {
        $name = str_replace('/', '-', $name);
        return str_starts_with($name, 'smartcloud-ai-kit-') &&
            in_array(substr($name, strlen('smartcloud-ai-kit-')), array_merge(self::SYNC_ADMIN, array(self::EXPLAIN_SYNC_POST, self::PROPOSE_PRESENTATION)), true)
            ? 'site_build' : $capability;
    }

    public function can_explain_knowledge_sync_post(mixed $input = null): bool
    {
        $actor = class_exists(ActorIdentity::class) ? ActorIdentity::context() : null;
        $grant = $actor && method_exists($actor, 'allows_operation') ? $actor->allows_operation('ai-kit.knowledge.read') : null;
        if ($grant !== null) {
            return $grant;
        }
        if ($this->check_permission($input) === true) {
            return true;
        }
        return $this->can_manage_knowledge_sync();
    }

    public function knowledge_permission(mixed $permission, string $name): mixed
    {
        return match ($name) {
            'smartcloud-ai-kit-get-knowledge-sync-config', 'smartcloud-ai-kit-get-knowledge-sync-policy',
            'smartcloud-ai-kit-get-knowledge-sync-status', 'smartcloud-ai-kit-explain-knowledge-sync-post',
            'smartcloud-ai-kit-list-knowledge-metadata', 'smartcloud-ai-kit-get-knowledge-metadata-diff' => 'ai-kit.knowledge.read',
            'smartcloud-ai-kit-update-knowledge-sync-settings', 'smartcloud-ai-kit-update-knowledge-sync-policy' => 'ai-kit.knowledge.write',
            'smartcloud-ai-kit-request-knowledge-sync' => 'ai-kit.knowledge.sync',
            'smartcloud-ai-kit-review-chatbot-presentation' => 'ai-kit.presentation.read',
            'smartcloud-ai-kit-request-chatbot-presentation-approval' => 'ai-kit.presentation.propose',
            default => $permission,
        };
    }

    public function can_manage_knowledge_sync(mixed $input = null, string $permission = 'ai-kit.knowledge.read'): bool
    {
        $actor = class_exists(ActorIdentity::class) ? ActorIdentity::context() : null;
        $grant = $actor && method_exists($actor, 'allows_operation') ? $actor->allows_operation($permission) : null;
        if ($grant !== null) {
            return $grant;
        }
        if (current_user_can('manage_options')) {
            return true;
        }
        return $actor !== null && $actor->source() === 'cognito' && $actor->role() === 'site-builder'
            && in_array($actor->mode(), array('PROTECTED', 'PROTECTED_REQUIRED'), true)
            && in_array('composer.site.build', $actor->scopes(), true);
    }

    protected function extra_abilities(): array
    {
        $abilities = array(
            array(
                'suffix' => self::REVIEW_PRESENTATION,
                'description' => 'Inspect this site’s saved chatbot presentation. Optionally validate proposed presentation values against the current revision and preview changed field names. Saving requires WordPress admin.',
                'method' => 'review_chatbot_presentation',
                'input_schema' => array('type' => 'object', 'additionalProperties' => false, 'properties' => array(
                    'proposal' => array('type' => 'object', 'additionalProperties' => false, 'required' => array('revision', 'values'), 'properties' => array(
                        'revision' => array('type' => 'string', 'pattern' => '^[a-f0-9]{64}$'),
                        'values' => array('type' => 'object', 'additionalProperties' => false, 'properties' => array(
                            'enableChatbot' => array('type' => 'boolean'), 'title' => array('type' => 'string', 'maxLength' => 500),
                            'greeting' => array('type' => 'string', 'maxLength' => 4000), 'placeholder' => array('type' => 'string', 'maxLength' => 500),
                            'openButtonPosition' => array('type' => 'string', 'enum' => array('bottom-right', 'bottom-left', 'top-right', 'top-left')),
                            'brandColor' => array('type' => 'string', 'pattern' => '^(#[a-fA-F0-9]{6})?$'),
                        )),
                    )),
                )),
            ),
            array(
                'suffix' => 'get-knowledge-sync-config',
                'description' => 'Read the active profile’s Knowledge Sync settings, eligible post types, policies and their revisions. Enrollment credentials are excluded.',
                'method' => 'get_knowledge_sync_config',
                'input_schema' => $this->empty_input_schema(),
            ),
            array(
                'suffix' => 'update-knowledge-sync-settings',
                'description' => 'Patch Knowledge Sync timing, batch sizes, or the Static Publisher release gate using settings_revision. A release gate with active policies requires WordPress admin to disable.',
                'method' => 'update_knowledge_sync_settings',
                'input_schema' => $this->sync_patch_schema(false),
                'meta' => array('readonly' => false, 'operation' => 'update', 'human_approval_required' => true, 'agent_draft_safe' => false),
            ),
            array(
                'suffix' => 'update-knowledge-sync-policy',
                'description' => 'Patch one public post type’s capture policy using policies_revision. New policies default to manual KB review. Automatic approval is chosen in WordPress admin.',
                'method' => 'update_knowledge_sync_policy',
                'input_schema' => $this->sync_patch_schema(true),
                'meta' => array('readonly' => false, 'operation' => 'update', 'human_approval_required' => true, 'agent_draft_safe' => false),
            ),
            array(
                'suffix' => 'list-knowledge-metadata',
                'description' => 'Return safe configured AI-Kit knowledge metadata vocabulary.',
                'method' => 'list_knowledge_metadata',
                'input_schema' => $this->empty_input_schema(),
            ),
            array(
                'suffix' => 'get-knowledge-sync-policy',
                'description' => 'Return the configured automatic Knowledge Base sync policy without private key material.',
                'method' => 'get_knowledge_sync_policy',
                'input_schema' => $this->knowledge_sync_policy_input_schema(),
            ),
            array(
                'suffix' => self::EXPLAIN_SYNC_POST,
                'description' => 'Explain whether a post is eligible for Knowledge Sync capture. External Site Builders can inspect public posts. Private posts require WordPress read access.',
                'method' => 'explain_knowledge_sync_post',
                'input_schema' => $this->knowledge_sync_post_input_schema(),
                'output_schema' => $this->knowledge_sync_post_output_schema(),
            ),
            array(
                'suffix' => 'get-knowledge-sync-status',
                'description' => 'Return local Knowledge Base sync queue, baseline, schedule, and enrollment status.',
                'method' => 'get_knowledge_sync_status',
                'input_schema' => $this->empty_input_schema(),
            ),
            array(
                'suffix' => 'get-knowledge-metadata-diff',
                'description' => 'Compare the current WordPress-derived vocabulary with its last accepted version.',
                'method' => 'get_knowledge_metadata_diff',
                'input_schema' => $this->empty_input_schema(),
            ),
            array(
                'suffix' => 'request-knowledge-sync',
                'description' => 'Request a scheduled Knowledge Base sync pass without bypassing configured content-review policy.',
                'method' => 'request_knowledge_sync',
                'input_schema' => $this->knowledge_sync_request_input_schema(),
                'meta' => array(
                    'readonly' => false,
                    'destructive' => false,
                    'idempotent' => false,
                    'operation' => 'request',
                    'agent_draft_safe' => true,
                    'human_approval_required' => true,
                ),
            ),
        );
        if (class_exists(ConfigurationReview::class)) {
            $proposal = $abilities[0];
            $proposal['suffix'] = self::PROPOSE_PRESENTATION;
            $proposal['description'] = 'Prepare the exact changed chatbot presentation fields at the observed revision for a WordPress administrator to review and save.';
            $proposal['method'] = 'request_chatbot_presentation_approval';
            $proposal['input_schema']['required'] = array('proposal');
            $proposal['meta'] = array('readonly' => false, 'idempotent' => false);
            $abilities[] = $proposal;
        }
        return $abilities;
    }

    public function review_chatbot_presentation(array $input = array()): array|WP_Error
    {
        if (!$this->can_manage_knowledge_sync(null, 'ai-kit.presentation.read')) {
            return new WP_Error('ai_kit_presentation_forbidden', __('Chatbot presentation access is forbidden.', 'smartcloud-ai-kit'), array('status' => 403));
        }
        return $this->presentation_review($input['proposal'] ?? null);
    }

    private function load_answers_settings(): void
    {
        $packaged = dirname(__DIR__) . '/admin/answers-settings.php';
        require_once is_file($packaged) ? $packaged : dirname(__DIR__) . '/admin/php/answers-settings.php';
    }

    private function presentation_review(?array $proposal): array|WP_Error
    {
        $this->load_answers_settings();
        if ($proposal !== null) {
            $validated = AnswersSettings::validatePresentationChange($proposal);
            if (is_wp_error($validated)) {
                return $validated;
            }
        }
        $relay = defined('WPSUITE_MCP_RELAY') ? WPSUITE_MCP_RELAY : null;
        $site = is_array($relay) && is_string($relay['site'] ?? null) ? $relay['site'] : null;
        $saved = AnswersSettings::readPresentation($site);
        if (is_wp_error($saved)) {
            return $saved;
        }
        $result = array('provider' => $this->provider_id, 'contract_version' => $this->contract_version)
            + array_intersect_key($saved, array_fill_keys(array('connected', 'revision', 'values', 'backend_configured'), true));
        if ($proposal !== null) {
            if (!$saved['connected'] || !hash_equals($saved['revision'], $proposal['revision'])) {
                return new WP_Error('ai_kit_presentation_conflict', __('Reload the saved chatbot presentation before reviewing a change.', 'smartcloud-ai-kit'), array('status' => 409));
            }
            $result['changed_fields'] = array_keys(array_filter($proposal['values'],
                static fn(mixed $value, string $key): bool => ($saved['values'][$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));
        }
        return $result;
    }

    public function request_chatbot_presentation_approval(array $input): array|WP_Error
    {
        if (!ConfigurationReview::can_request('ai-kit.presentation.propose')) {
            return new WP_Error('ai_kit_presentation_forbidden', __('Chatbot proposal access is required.', 'smartcloud-ai-kit'), array('status' => 403));
        }
        $proposal = $input['proposal'];
        $review = $this->presentation_review($proposal);
        if (is_wp_error($review)) return $review;
        $identity = array('provider' => $this->provider_id, 'contract_version' => $this->contract_version);
        $values = array_intersect_key($proposal['values'], array_flip($review['changed_fields']));
        if (!$values) return $identity + array('status' => 'no_changes', 'revision' => $review['revision']);
        $lines = array();
        foreach ($values as $field => $value) {
            $lines[] = $field . ' · ' . (string) wp_json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        $result = ConfigurationReview::request('wpsuite_review_chatbot_presentation', 'ai-kit.presentation.propose',
            array('revision' => $review['revision'], 'values' => $values), $lines);
        return is_wp_error($result) ? $result : $identity + $result;
    }

    public function get_knowledge_sync_policy(array $input = array()): array|WP_Error
    {
        if (!class_exists('\\SmartCloud\\WPSuite\\AiKit\\KnowledgeBase\\KnowledgeSyncPolicyStore')) {
            return new WP_Error('smartcloud_ai_kit_knowledge_sync_unavailable', __('Knowledge sync is unavailable.', 'smartcloud-ai-kit'));
        }
        $store = new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPolicyStore();
        $post_type = sanitize_key((string) ($input['post_type'] ?? ''));
        return array(
            'provider' => $this->provider_id,
            'contract_version' => $this->contract_version,
            'post_type' => $post_type !== '' ? $post_type : null,
            'policies' => $post_type !== ''
                ? array($post_type => $store->getForPostType($post_type))
                : $store->getAll(),
        );
    }

    public function get_knowledge_sync_config(array $input = array()): array|WP_Error
    {
        if ($error = $this->sync_admin_error()) {
            return $error;
        }
        $settings = (new KnowledgeSyncSettingsStore())->get();
        unset($settings['backendBaseUrl'], $settings['keyStorageMode'], $settings['environment']);
        $types = array();
        foreach (get_post_types(array('public' => true, 'show_ui' => true), 'objects') as $type) {
            if ($type->name !== 'attachment' && \SmartCloud\WPSuite\AiKit\KnowledgeBase\knowledge_sync_post_type_is_viewable($type)) {
                $types[$type->name] = array(
                    'taxonomies' => array_keys(array_filter(get_object_taxonomies($type->name, 'objects'), static fn($taxonomy): bool => !empty($taxonomy->public))),
                    'structured_fields' => array_slice(KnowledgeSyncStructuredContent::candidates($type->name), 0, 32),
                );
            }
        }
        return array('provider' => $this->provider_id, 'contract_version' => $this->contract_version,
            'settings' => $settings, 'settings_revision' => KnowledgeSyncConfiguration::revision(KnowledgeSyncSettingsStore::OPTION_NAME),
            'policies' => (new KnowledgeSyncPolicyStore())->getAll(), 'policies_revision' => KnowledgeSyncConfiguration::revision(KnowledgeSyncPolicyStore::OPTION_NAME),
            'available_post_types' => $types);
    }

    public function update_knowledge_sync_settings(array $input): array|WP_Error
    {
        return $this->update_sync_config($input, false);
    }

    public function update_knowledge_sync_policy(array $input): array|WP_Error
    {
        return $this->update_sync_config($input, true);
    }

    private function sync_admin_error(string $permission = 'ai-kit.knowledge.read'): ?WP_Error
    {
        if (!$this->can_manage_knowledge_sync(null, $permission)) {
            return new WP_Error('knowledge_sync_forbidden', __('You cannot manage Knowledge Sync.', 'smartcloud-ai-kit'), array('status' => 403));
        }
        return class_exists(KnowledgeSyncSettingsStore::class) ? null
            : new WP_Error('knowledge_sync_unavailable', __('Knowledge Sync is unavailable.', 'smartcloud-ai-kit'), array('status' => 503));
    }

    private function update_sync_config(array $input, bool $policy): array|WP_Error
    {
        if ($error = $this->sync_admin_error('ai-kit.knowledge.write')) {
            return $error;
        }
        $schema = $this->sync_patch_schema($policy);
        $valid = rest_validate_value_from_schema($input, $schema, 'input');
        if (is_wp_error($valid)) {
            return $valid;
        }
        $input = rest_sanitize_value_from_schema($input, $schema, 'input');
        $values = $input['values'];
        try {
            if ($policy) {
                $type = $input['post_type'];
                $typeObject = get_post_type_object($type);
                if ($type === 'attachment' || !\SmartCloud\WPSuite\AiKit\KnowledgeBase\knowledge_sync_post_type_is_viewable($typeObject) || empty($typeObject->show_ui)) {
                    throw new \InvalidArgumentException('Choose a publicly viewable post type with a WordPress admin UI.');
                }
                $publicTaxonomies = array_filter(get_object_taxonomies($type, 'objects'), static fn($taxonomy): bool => !empty($taxonomy->public));
                if (array_diff($values['includeTaxonomies'] ?? array(), array_keys($publicTaxonomies))) {
                    throw new \InvalidArgumentException('Choose public taxonomies registered for this post type.');
                }
                return array('provider' => $this->provider_id, 'contract_version' => $this->contract_version)
                    + (new KnowledgeSyncPolicyStore())->saveForPostType($type, $values, $input['revision']);
            }
            $saved = (new KnowledgeSyncSettingsStore())->save($values, $input['revision']);
            unset($saved['settings']['backendBaseUrl'], $saved['settings']['keyStorageMode'], $saved['settings']['environment']);
            return array('provider' => $this->provider_id, 'contract_version' => $this->contract_version) + $saved;
        } catch (KnowledgeSyncConfigurationConflict $error) {
            return new WP_Error('knowledge_sync_conflict', $error->getMessage(), array('status' => 409));
        } catch (\InvalidArgumentException $error) {
            return new WP_Error('knowledge_sync_invalid_config', $error->getMessage(), array('status' => 400));
        }
    }

    private function sync_patch_schema(bool $policy): array
    {
        $slug = array('type' => 'string', 'pattern' => '^[a-z0-9_-]+$', 'maxLength' => 32);
        $bounded = static fn(int $minimum, int $maximum): array => array('type' => 'integer', 'minimum' => $minimum, 'maximum' => $maximum);
        $values = $policy ? array(
            'enabled' => array('type' => 'boolean'),
            'reviewPolicy' => array('type' => 'string', 'enum' => array('manual-kb-review', 'disabled')),
            'includeTaxonomies' => array('type' => 'array', 'maxItems' => 32, 'uniqueItems' => true, 'items' => $slug),
            'structuredContent' => array('type' => 'object', 'additionalProperties' => false, 'required' => array('enabled', 'fields'), 'properties' => array(
                'enabled' => array('type' => 'boolean'),
                'fields' => array('type' => 'array', 'maxItems' => 32, 'items' => array('type' => 'object', 'additionalProperties' => true,
                    'required' => array('targetKey', 'type', 'description'), 'properties' => array(
                        'sourceMetaKey' => array('type' => 'string'), 'sourcePostField' => array('type' => 'string'),
                        'targetKey' => array('type' => 'string'), 'type' => array('type' => 'string'), 'description' => array('type' => 'string'),
                    ))),
            )),
        ) : array(
            'baselinePageSize' => $bounded(10, 200), 'transportBatchSize' => $bounded(1, 100), 'syncIntervalMinutes' => $bounded(5, 1440),
            'publicReleaseGate' => array('type' => 'string', 'enum' => array('disabled', 'static-publisher')),
        );
        return array('type' => 'object', 'additionalProperties' => false, 'required' => $policy ? array('revision', 'values', 'post_type') : array('revision', 'values'),
            'properties' => array('revision' => array('type' => 'string', 'pattern' => '^[a-f0-9]{64}$'),
                'values' => array('type' => 'object', 'minProperties' => 1, 'additionalProperties' => false, 'properties' => $values),
            ) + ($policy ? array('post_type' => $slug) : array()));
    }

    public function explain_knowledge_sync_post(array $input): array|WP_Error
    {
        $post_id = (int) ($input['post_id'] ?? 0);
        if (!class_exists('\\SmartCloud\\WPSuite\\AiKit\\KnowledgeBase\\KnowledgeSyncPolicyStore')) {
            return new WP_Error('smartcloud_ai_kit_knowledge_sync_unavailable', __('Knowledge sync is unavailable.', 'smartcloud-ai-kit'));
        }
        $post = $post_id > 0 && $this->can_explain_knowledge_sync_post($input) ? get_post($post_id) : null;
        if (!$post instanceof \WP_Post || (!current_user_can('read_post', $post_id) &&
            !\SmartCloud\WPSuite\AiKit\KnowledgeBase\knowledge_sync_post_is_public($post))) {
            return new WP_Error('smartcloud_ai_kit_post_unavailable', __('Post is unavailable.', 'smartcloud-ai-kit'));
        }
        $policy = (new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPolicyStore())->getForPostType($post->post_type);
        $reason = 'eligible';
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            $reason = 'revision-or-autosave';
        } elseif ($policy === null) {
            $reason = 'policy-not-configured';
        } elseif (empty($policy['enabled']) || ($policy['reviewPolicy'] ?? 'disabled') === 'disabled') {
            $reason = 'policy-disabled';
        } elseif (!\SmartCloud\WPSuite\AiKit\KnowledgeBase\knowledge_sync_post_type_is_viewable(get_post_type_object($post->post_type))) {
            $reason = 'post-type-not-viewable';
        } elseif (!\SmartCloud\WPSuite\AiKit\KnowledgeBase\knowledge_sync_post_is_public($post) &&
            \SmartCloud\WPSuite\AiKit\KnowledgeBase\knowledge_sync_private_article($post) === null) {
            $reason = 'source-not-eligible';
        }
        return array(
            'provider' => $this->provider_id,
            'contract_version' => $this->contract_version,
            'post_id' => $post_id,
            'post_type' => $post->post_type,
            'eligible' => $reason === 'eligible',
            'reason' => $reason,
            'review_policy' => $policy['reviewPolicy'] ?? null,
        );
    }

    public function get_knowledge_sync_status(array $input = array()): array|WP_Error
    {
        if (!class_exists('\\SmartCloud\\WPSuite\\AiKit\\KnowledgeBase\\KnowledgeSyncSettingsStore')) {
            return new WP_Error('smartcloud_ai_kit_knowledge_sync_unavailable', __('Knowledge sync is unavailable.', 'smartcloud-ai-kit'));
        }
        $settings = (new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncSettingsStore())->get();
        $transport_status = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncTransport::create()->localStatus();
        unset($settings['backendBaseUrl']);
        return array(
            'provider' => $this->provider_id,
            'contract_version' => $this->contract_version,
            'settings' => $settings,
            'policies' => (new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPolicyStore())->getAll(),
            'outbox' => (new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncOutboxRepository())->counts(),
            'baselines' => (new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncBaselineRepository())->listAll(),
            'last_run' => get_option(\SmartCloud\WPSuite\AiKit\KnowledgeBase\BackendProfileState::optionName(\SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncRuntime::LAST_RUN_OPTION), null),
            'next_run_gmt' => ($timestamp = wp_next_scheduled(\SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncRuntime::CRON_HOOK, BackendProfileState::cronArgs()))
                ? gmdate('c', $timestamp)
                : null,
            'transport' => array(
                'configured' => !empty($transport_status['configured']),
                'enrolled' => !empty($transport_status['enrolled']),
                'key_storage_mode' => $settings['keyStorageMode'],
                'backend_compatibility' => $transport_status['backendCompatibility'] ?? array('status' => 'unconfigured'),
                'remote_status' => $transport_status['remoteStatus'] ?? null,
                'remote_error' => $transport_status['remoteError'] ?? null,
            ),
        );
    }

    public function get_knowledge_metadata_diff(array $input = array()): array|WP_Error
    {
        if (!class_exists('\\SmartCloud\\WPSuite\\AiKit\\KnowledgeBase\\KnowledgeSyncVocabularyService')) {
            return new WP_Error('smartcloud_ai_kit_knowledge_sync_unavailable', __('Knowledge sync is unavailable.', 'smartcloud-ai-kit'));
        }
        return array(
            'provider' => $this->provider_id,
            'contract_version' => $this->contract_version,
            'diff' => (new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncVocabularyService())->metadataDiff(),
        );
    }

    public function request_knowledge_sync(array $input): array|WP_Error
    {
        if ($error = $this->sync_admin_error('ai-kit.knowledge.sync')) {
            return $error;
        }
        if (($input['confirm_review_boundary'] ?? null) !== true) {
            return new WP_Error(
                'smartcloud_ai_kit_knowledge_sync_confirmation_required',
                __('Explicit confirmation of the configured review boundary is required.', 'smartcloud-ai-kit')
            );
        }
        if (!class_exists('\\SmartCloud\\WPSuite\\AiKit\\KnowledgeBase\\KnowledgeSyncTransport')) {
            return new WP_Error('smartcloud_ai_kit_knowledge_sync_unavailable', __('Knowledge sync is unavailable.', 'smartcloud-ai-kit'));
        }
        $transport = \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncTransport::create();
        $status = $transport->localStatus();
        $automation_version = (int) ($status['backendCompatibility']['capabilities']['knowledge.automation'] ?? 0);
        if (empty($status['enrolled']) || $automation_version < 2) {
            return new WP_Error(
                'smartcloud_ai_kit_knowledge_sync_backend_unavailable',
                __('A verified, enrolled Knowledge Base automation backend is required.', 'smartcloud-ai-kit')
            );
        }
        $policies = (new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncPolicyStore())->getAll();
        $enabled = array_filter($policies, static fn(array $policy): bool => !empty($policy['enabled']) && ($policy['reviewPolicy'] ?? 'disabled') !== 'disabled');
        if ($enabled === array()) {
            return new WP_Error(
                'smartcloud_ai_kit_knowledge_sync_policy_disabled',
                __('Enable at least one Knowledge Base content policy before requesting synchronization.', 'smartcloud-ai-kit')
            );
        }
        if (array_key_exists('post_id', $input)) {
            $explanation = $this->explain_knowledge_sync_post($input);
            if (is_wp_error($explanation) || !$explanation['eligible']) {
                return new WP_Error('knowledge_sync_post_unavailable', __('This post is unavailable or ineligible for Knowledge Sync.', 'smartcloud-ai-kit'), array('status' => 400));
            }
            $post = get_post($explanation['post_id']);
            if (!$post instanceof \WP_Post || $post->post_type !== $explanation['post_type'] ||
                (!current_user_can('read_post', $post->ID) && !\SmartCloud\WPSuite\AiKit\KnowledgeBase\knowledge_sync_post_is_public($post))) {
                return new WP_Error('knowledge_sync_post_unavailable', __('This post is unavailable or ineligible for Knowledge Sync.', 'smartcloud-ai-kit'), array('status' => 400));
            }
            $capture = new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncCapture(
                new KnowledgeSyncPolicyStore(), new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncOutboxRepository());
            $capture->onAfterInsertPost($post->ID, $post, true, $post);
        }
        $scheduled = time() + 1;
        $result = wp_schedule_single_event(
            $scheduled,
            \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncRuntime::CRON_HOOK,
            BackendProfileState::cronArgs(),
            true
        );
        if (is_wp_error($result) && $result->get_error_code() !== 'duplicate_event') {
            return $result;
        }
        if ($result === false) {
            return new WP_Error('knowledge_sync_schedule_failed', __('Knowledge Sync could not be scheduled.', 'smartcloud-ai-kit'), array('status' => 503));
        }
        if (is_wp_error($result)) {
            $scheduled = wp_next_scheduled(\SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncRuntime::CRON_HOOK, BackendProfileState::cronArgs()) ?: $scheduled;
        }
        (new \SmartCloud\WPSuite\AiKit\KnowledgeBase\KnowledgeSyncAuditRepository())->record(
            'ability-request',
            'scheduled',
            array('reviewPolicies' => array_values(array_unique(array_column($enabled, 'reviewPolicy'))))
        );
        return array(
            'provider' => $this->provider_id,
            'status' => 'scheduled',
            'scheduled_gmt' => gmdate('c', $scheduled),
            'review_policies' => array_values(array_unique(array_column($enabled, 'reviewPolicy'))),
            'review_boundary_preserved' => true,
        );
    }

    public function get_runtime_capabilities(array $input = array()): array
    {
        $block_status = $this->block_registration_status($this->blocks);
        $metadata = $this->knowledge_metadata();
        $missing = array();

        foreach ($block_status as $block_name => $registered) {
            if (!$registered) {
                $missing[] = 'block-not-registered:' . $block_name;
            }
        }

        return array(
            'provider' => $this->provider_id,
            'provider_version' => $this->plugin_version,
            'contract_version' => $this->contract_version,
            'components' => $this->components,
            'block_registration' => $block_status,
            'readiness' => array(
                'block_materialization' => empty($missing),
                'local_on_device_ai' => 'browser-check-required',
                'backend_ai' => $this->backend_ready_state(),
                'frontend_prompt_routes' => 'configured-client-side',
                'admin_routes' => class_exists('\WP_REST_Controller') ? 'available' : 'unavailable',
                'knowledge_base' => $metadata['status'],
                'metadata_filters' => $metadata['status'],
            ),
            'runtime_ready' => empty($missing),
            'missing_requirements' => $missing,
            'warnings' => array(),
        );
    }

    public function list_components(array $input = array()): array
    {
        $items = array();
        foreach ($this->components as $component) {
            $contract = $this->component_contract($component);
            $items[] = array(
                'id' => $component,
                'label' => $contract['label'],
                'block_names' => $contract['block_names'],
                'required_registered_block_types' => $contract['block_names'],
                'materializable' => true,
            );
        }

        return array(
            'provider' => $this->provider_id,
            'contract_version' => $this->contract_version,
            'components' => $items,
        );
    }

    public function get_component_schema(array $input): array|WP_Error
    {
        $component = sanitize_key((string) ($input['component'] ?? ''));
        if (!in_array($component, $this->components, true)) {
            return new WP_Error('smartcloud_ai_kit_component_not_available', __('Unknown AI-Kit component.', 'smartcloud-ai-kit'));
        }

        $semantic_schema = array(
            'type' => 'object',
            'description' => 'AI-Kit semantic attributes. Fixed block attributes are derived from the current block.json files.',
            'additionalProperties' => true,
        );
        if ($component === 'feature') {
            $semantic_schema['properties'] = array(
                'mode' => array('type' => 'string', 'enum' => $this->supported_feature_modes(), 'default' => 'summarize'),
            );
        }

        return array(
            'provider' => $this->provider_id,
            'contract_version' => $this->contract_version,
            'component' => $component,
            'semantic_schema' => $semantic_schema,
            'block_contract' => $this->component_contract($component),
        );
    }

    public function materialize_component(array $input): array|WP_Error
    {
        $component = sanitize_key((string) ($input['component'] ?? ''));
        if (!in_array($component, $this->components, true)) {
            return new WP_Error('smartcloud_ai_kit_component_not_available', __('Unknown AI-Kit component.', 'smartcloud-ai-kit'));
        }

        $spec = is_array($input['spec'] ?? null) ? $input['spec'] : array();
        $block_name = $this->component_block_name($component);
        $attrs = $this->filter_attrs($this->plugin_path, $block_name, $spec);

        if ($component === 'feature') {
            $mode = (string) ($attrs['mode'] ?? 'summarize');
            if (!in_array($mode, $this->supported_feature_modes(), true)) {
                return new WP_Error('smartcloud_ai_kit_invalid_mode', __('Unknown AI-Kit feature mode.', 'smartcloud-ai-kit'));
            }
            $attrs['mode'] = $mode;
        }

        if (in_array($component, array('doc-search', 'kb-section'), true)) {
            $metadata_error = $this->validate_metadata_attrs($attrs);
            if (is_wp_error($metadata_error)) {
                return $metadata_error;
            }
        }

        $runtime = $this->get_runtime_capabilities();

        return $this->materialization_result(
            $component,
            array($this->block($block_name, $attrs)),
            (bool) $runtime['runtime_ready'],
            $runtime['missing_requirements'],
            $runtime['warnings']
        );
    }

    public function validate_block_tree(array $input): array
    {
        $blocks = is_array($input['blocks'] ?? null) ? $input['blocks'] : array();
        $errors = array();
        $this->validate_nodes($blocks, '', $errors);

        return $this->validation_result($blocks, $errors);
    }

    public function list_knowledge_metadata(array $input = array()): array
    {
        return array(
            'provider' => $this->provider_id,
            'contract_version' => $this->contract_version,
            'knowledge_metadata' => $this->knowledge_metadata(),
        );
    }

    private function validate_nodes(array $blocks, string $path, array &$errors, ?string $parent = null, bool $allow_container_descendants = false): void
    {
        if ($this->count_blocks($blocks) > 500) {
            $errors[] = $this->validation_issue('smartcloud_ai_kit_block_tree_too_large', 'The AI-Kit block tree exceeds the provider block limit.', $path);
            return;
        }

        foreach ($blocks as $index => $block) {
            $current_path = $path . '/' . $index;
            if (!is_array($block)) {
                $errors[] = $this->validation_issue('smartcloud_ai_kit_invalid_block', 'Block node must be an object.', $current_path);
                continue;
            }

            $name = (string) ($block['blockName'] ?? '');
            if ($name === self::REACT_FALLBACK_BLOCK) {
                if (!in_array($parent, array('smartcloud-ai-kit/feature', 'smartcloud-ai-kit/doc-search'), true)) {
                    $errors[] = $this->validation_issue('smartcloud_ai_kit_fallback_parent_invalid', 'The React fallback block is accepted only as a direct AI Feature or Doc Search child.', $current_path);
                }
                continue;
            }
            if (!in_array($name, $this->blocks, true)) {
                if (!$allow_container_descendants) {
                    $errors[] = $this->validation_issue('smartcloud_ai_kit_unknown_block', 'Only current AI-Kit blocks are accepted.', $current_path);
                    continue;
                }

                $this->validate_nodes(
                    is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : array(),
                    $current_path . '/innerBlocks',
                    $errors,
                    $name,
                    true
                );
                continue;
            }

            $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : array();
            foreach (array_keys($attrs) as $attr) {
                if (!in_array($attr, array_keys($this->block_attributes($this->plugin_path, $name)), true) && !in_array($attr, array('anchor', 'className', 'style', 'lock', 'metadata'), true)) {
                    $errors[] = $this->validation_issue('smartcloud_ai_kit_unknown_attribute', 'Unknown AI-Kit block attribute.', $current_path . '/attrs/' . $attr);
                }
            }

            if ($name === 'smartcloud-ai-kit/feature' && isset($attrs['mode']) && !in_array((string) $attrs['mode'], $this->supported_feature_modes(), true)) {
                $errors[] = $this->validation_issue('smartcloud_ai_kit_invalid_mode', 'Unknown AI-Kit feature mode.', $current_path . '/attrs/mode');
            }

            $metadata_error = $this->validate_metadata_attrs($attrs);
            if (is_wp_error($metadata_error)) {
                $errors[] = $this->validation_issue($metadata_error->get_error_code(), $metadata_error->get_error_message(), $current_path . '/attrs');
            }

            $this->validate_nodes(
                is_array($block['innerBlocks'] ?? null) ? $block['innerBlocks'] : array(),
                $current_path . '/innerBlocks',
                $errors,
                $name,
                'smartcloud-ai-kit/kb-section' === $name
            );
        }
    }

    private function validate_metadata_attrs(array $attrs): bool|WP_Error
    {
        foreach (array('category', 'subcategory') as $field) {
            if (array_key_exists($field, $attrs) && $attrs[$field] !== '' && !$this->valid_metadata_label($attrs[$field])) {
                return new WP_Error('smartcloud_ai_kit_invalid_metadata', sprintf('Invalid AI-Kit KB %s.', $field));
            }
        }

        if (array_key_exists('tags', $attrs)) {
            if (!is_array($attrs['tags']) || count($attrs['tags']) > 100) {
                return new WP_Error('smartcloud_ai_kit_invalid_metadata', __('AI-Kit KB tags must be an array of at most 100 values.', 'smartcloud-ai-kit'));
            }
            foreach ($attrs['tags'] as $tag) {
                if (!$this->valid_metadata_label($tag)) {
                    return new WP_Error('smartcloud_ai_kit_invalid_metadata', __('Invalid AI-Kit KB tag.', 'smartcloud-ai-kit'));
                }
            }
        }

        return true;
    }

    private function valid_metadata_label(mixed $value): bool
    {
        // KB section overrides are authored strings, not foreign keys into the
        // generated metadata table. Its vocabulary is a discovery aid and may
        // be incomplete (or contain display labels instead of legacy slugs).
        return is_string($value) && trim($value) !== '' && strlen($value) <= 256;
    }

    private function knowledge_metadata(): array
    {
        global $wpdb;

        $cache_group = 'smartcloud_ai_kit_abilities';
        $db_version = (string) get_option(\SmartCloud\WPSuite\AiKit\KnowledgeBase\BackendProfileState::optionName('smartcloud_ai_kit_db_version'), '0');
        $cache_key = 'knowledge_metadata_' . md5($db_version);
        $cached = wp_cache_get($cache_key, $cache_group);
        if (is_array($cached)) {
            return $cached;
        }

        if ($db_version === '0') {
            $metadata = array(
                'status' => 'metadata-feature-unavailable',
                'categories' => array(),
                'subcategories' => array(),
                'tags' => array(),
                'limit' => 200,
            );
            wp_cache_set($cache_key, $metadata, $cache_group, 5 * MINUTE_IN_SECONDS);
            return $metadata;
        }

        $table = \SmartCloud\WPSuite\AiKit\KnowledgeBase\BackendProfileState::table('kb_generated');
        $previous_suppress = $wpdb->suppress_errors(true);
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom AI-Kit KB metadata table has no WordPress core API; result is cached with wp_cache_get/wp_cache_set.
            $rows = $wpdb->get_results(
                $wpdb->prepare('SELECT category, subcategory, tags_json FROM %i LIMIT 500', $table),
                ARRAY_A
            );
        } finally {
            $wpdb->suppress_errors($previous_suppress);
        }

        if (!is_array($rows)) {
            $metadata = array(
                'status' => 'metadata-feature-unavailable',
                'categories' => array(),
                'subcategories' => array(),
                'tags' => array(),
                'limit' => 200,
            );
            wp_cache_set($cache_key, $metadata, $cache_group, 5 * MINUTE_IN_SECONDS);
            return $metadata;
        }

        $categories = array();
        $subcategories = array();
        $tags = array();

        foreach (is_array($rows) ? $rows : array() as $row) {
            $this->add_vocab_value($categories, (string) ($row['category'] ?? ''));
            $this->add_vocab_value($subcategories, (string) ($row['subcategory'] ?? ''));
            $decoded_tags = json_decode((string) ($row['tags_json'] ?? '[]'), true);
            foreach (is_array($decoded_tags) ? $decoded_tags : array() as $tag) {
                $this->add_vocab_value($tags, (string) $tag);
            }
        }

        $ready = !empty($categories) || !empty($subcategories) || !empty($tags);

        $metadata = array(
            'status' => $ready ? 'ready' : 'configured-but-empty',
            'categories' => array_values($categories),
            'subcategories' => array_values($subcategories),
            'tags' => array_values($tags),
            'limit' => 200,
        );
        wp_cache_set($cache_key, $metadata, $cache_group, 5 * MINUTE_IN_SECONDS);

        return $metadata;
    }

    private function add_vocab_value(array &$target, string $value): void
    {
        $value = trim($value);
        if ($value === '' || count($target) >= 200) {
            return;
        }
        $target[$value] = array(
            'id' => $value,
            'label' => $value,
        );
    }

    private function component_contract(string $component): array
    {
        $block_name = $this->component_block_name($component);

        return array(
            'label' => match ($component) {
                'feature' => 'AI Feature',
                'doc-search' => 'Doc Search',
                default => 'KB Section',
            },
            'block_names' => array($block_name),
            'attributes' => array(
                $block_name => $this->block_attributes($this->plugin_path, $block_name),
            ),
        );
    }

    private function component_block_name(string $component): string
    {
        return match ($component) {
            'feature' => 'smartcloud-ai-kit/feature',
            'doc-search' => 'smartcloud-ai-kit/doc-search',
            default => 'smartcloud-ai-kit/kb-section',
        };
    }

    /**
     * Resolve the public feature block to its historical ai-feature build directory.
     *
     * The registered block name intentionally remains smartcloud-ai-kit/feature,
     * while its source/build folder predates that public slug.
     */
    protected function block_attributes(string $plugin_path, string $block_name): array
    {
        if ($block_name === 'smartcloud-ai-kit/feature') {
            $metadata = $this->block_metadata($plugin_path, 'ai-feature');
            return is_array($metadata['attributes'] ?? null) ? $metadata['attributes'] : array();
        }

        return parent::block_attributes($plugin_path, $block_name);
    }

    /**
     * @return string[]
     */
    private function supported_feature_modes(): array
    {
        return array('summarize', 'proofread', 'write', 'rewrite', 'translate');
    }

    private function knowledge_sync_post_input_schema(): array
    {
        return array('type' => 'object', 'required' => array('post_id'), 'properties' => array(
            'post_id' => array('type' => 'integer', 'minimum' => 1),
        ), 'additionalProperties' => false);
    }

    private function knowledge_sync_post_output_schema(): array
    {
        return array('type' => 'object', 'required' => array('provider', 'contract_version', 'post_id', 'post_type', 'eligible', 'reason', 'review_policy'), 'properties' => array(
            'provider' => array('type' => 'string'),
            'contract_version' => array('type' => 'string'),
            'post_id' => array('type' => 'integer'),
            'post_type' => array('type' => 'string'),
            'eligible' => array('type' => 'boolean'),
            'reason' => array('type' => 'string', 'enum' => array('eligible', 'revision-or-autosave', 'policy-not-configured', 'policy-disabled', 'post-type-not-viewable', 'source-not-eligible')),
            'review_policy' => array('type' => array('string', 'null')),
        ), 'additionalProperties' => false);
    }

    private function knowledge_sync_policy_input_schema(): array
    {
        return array(
            'type' => 'object',
            'properties' => array(
                'post_type' => array(
                    'type' => 'string',
                    'pattern' => '^[a-z0-9_-]+$',
                    'maxLength' => 20,
                ),
            ),
            'additionalProperties' => false,
        );
    }

    private function knowledge_sync_request_input_schema(): array
    {
        return array(
            'type' => 'object',
            'required' => array('confirm_review_boundary'),
            'properties' => array(
                'confirm_review_boundary' => array(
                    'type' => 'boolean',
                    'enum' => array(true),
                    'description' => 'Literal confirmation that the request must preserve every configured manual or publish-is-approval boundary.',
                ),
                'post_id' => array('type' => 'integer', 'minimum' => 1, 'description' => 'Optionally recapture one eligible post before requesting the next normal sync pass.'),
            ),
            'additionalProperties' => false,
        );
    }

    private function backend_ready_state(): string
    {
        return class_exists('\WP_REST_Controller') ? 'configured-client-side-or-backend-check-required' : 'unavailable';
    }
}

(new Provider())->bootstrap();
