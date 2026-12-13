<?php

namespace App\Reviews;

use App\Models\Organization;
use App\Models\Repository;
use App\Models\Team;
use CodeAdvisor\Review\ReviewText;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ReviewPolicy
{
    public const DEFAULTS = [
        'automatic_ai' => true,
        'automatic_security' => true,
        'every_mr' => true,
        'target_branches' => [],
        'mr_labels' => [],
        'cli_allowed' => true,
        'review_depth' => 'standard',
        'review_rules' => '',
        'ai_profile' => 'default',
        'allowed_profiles' => null,
        'include_history' => true,
        'scanners' => ['credentials', 'transport'],
        'frequency_minutes' => 0,
        'dashboard' => true,
        'gitlab' => false,
        'cli' => true,
        'gitlab_ai' => true,
        'gitlab_security' => true,
        'gitlab_inline' => true,
        'gitlab_summary' => true,
    ];

    public const SCANNERS = ['credentials', 'transport', 'gitleaks', 'semgrep', 'osv', 'trivy', 'checkov'];

    public static function effective(Repository $repository): array
    {
        return self::forScopes($repository->organization, $repository->team, $repository);
    }

    public static function forScopes(Organization $organization, ?Team $team = null, ?Repository $repository = null): array
    {
        $values = self::DEFAULTS;
        $sources = array_fill_keys(array_keys($values), 'default');
        $locked = [];
        $scopes = [
            'organization' => $organization->settings,
            'team' => $team?->settings,
            'repository' => $repository?->settings,
        ];
        foreach ($scopes as $scope => $settings) {
            foreach ($settings ?? [] as $key => $value) {
                if ($value !== null && array_key_exists($key, $values) && ! isset($locked[$key])) {
                    if ($key === 'allowed_profiles' && $values[$key] !== null) {
                        $value = array_values(array_intersect($values[$key], $value));
                    }
                    $values[$key] = $value;
                    $sources[$key] = $scope;
                }
            }
            foreach ($settings['locked_fields'] ?? [] as $key) {
                $locked[$key] ??= $scope;
            }
        }

        return compact('values', 'sources', 'locked');
    }

    public static function update(array $current, array $input): array
    {
        $rules = [];
        foreach (self::DEFAULTS as $key => $default) {
            $rules[$key] = ['sometimes', 'nullable', match ($key) {
                'review_depth' => Rule::in(['compact', 'standard', 'deep']),
                'frequency_minutes' => 'integer',
                'target_branches', 'mr_labels', 'allowed_profiles', 'scanners' => 'array',
                'review_rules', 'ai_profile' => 'string',
                default => 'boolean',
            }];
        }
        foreach (['target_branches', 'mr_labels'] as $key) {
            $rules[$key][] = 'max:30';
            $rules[$key.'.*'] = ['required', 'string', 'max:150'];
        }
        $rules['frequency_minutes'][] = 'between:0,1440';
        $rules['review_rules'][] = 'max:2000';
        $rules['ai_profile'][] = 'regex:/\A[a-zA-Z0-9_.-]{1,50}\z/';
        $rules['allowed_profiles'][] = 'max:20';
        $rules['allowed_profiles.*'] = ['required', 'regex:/\A[a-zA-Z0-9_.-]{1,50}\z/'];
        $rules['scanners.*'] = ['required', Rule::in(self::SCANNERS)];
        $rules['locked_fields'] = ['sometimes', 'nullable', 'array', 'max:'.count(self::DEFAULTS)];
        $rules['locked_fields.*'] = [Rule::in(array_keys(self::DEFAULTS))];
        $changes = Validator::make($input, $rules)->validate();
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($current[$key]);
            } else {
                $current[$key] = match ($key) {
                    'review_depth', 'ai_profile' => $value,
                    'review_rules' => ReviewText::clean($value, 2000),
                    'frequency_minutes' => (int) $value,
                    'target_branches', 'mr_labels', 'locked_fields', 'allowed_profiles', 'scanners' => array_values(array_unique($value)),
                    default => (bool) $value,
                };
            }
        }

        return $current;
    }

    public static function contextBudget(string $depth): int
    {
        return match ($depth) {
            'compact' => 6000,
            'deep' => 24000,
            default => 12000,
        };
    }

    public static function revision(array $policy): string
    {
        return hash('sha256', json_encode($policy, JSON_THROW_ON_ERROR));
    }

    public static function eligibleMergeRequest(array $policy, string $target, array $labels): bool
    {
        return $policy['every_mr']
            || (($policy['target_branches'] || $policy['mr_labels'])
                && (! $policy['target_branches'] || in_array($target, $policy['target_branches'], true))
                && (! $policy['mr_labels'] || array_intersect($labels, $policy['mr_labels'])));
    }
}
