<?php

namespace App\Support\Publication;

use App\Models\RightsComponent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Which rights components a source must have before any of its recipes may be
 * published (config macfood.publication.component_profiles), and which
 * profile each source has (macfood.publication.source_profiles, by slug).
 *
 * Fail closed: a source with no profile, or with an unknown profile, can
 * never be published, and every component of its profile must exist as a
 * present rights component. A component that is missing, or marked not
 * present, blocks publication; it is never treated as "not applicable".
 */
final class ComponentProfiles
{
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /**
     * @return array<string, list<string>> profile name => required components
     */
    public static function profiles(): array
    {
        $profiles = (array) config('macfood.publication.component_profiles', []);
        $out = [];
        foreach ($profiles as $name => $components) {
            if (! is_string($name) || ! preg_match(self::SLUG_PATTERN, str_replace('_', '-', $name))) {
                throw new InvalidArgumentException('Invalid component profile name in macfood.publication.component_profiles.');
            }
            $components = array_values(array_unique((array) $components));
            if ($components === []) {
                throw new InvalidArgumentException("Component profile \"{$name}\" must list at least one component.");
            }
            foreach ($components as $component) {
                if (! in_array($component, RightsComponent::COMPONENTS, true)) {
                    throw new InvalidArgumentException("Unknown rights component \"{$component}\" in component profile \"{$name}\".");
                }
            }
            if (! in_array('original_text', $components, true)) {
                throw new InvalidArgumentException("Component profile \"{$name}\" must require original_text.");
            }
            $out[$name] = $components;
        }

        return $out;
    }

    /**
     * Source slug => profile name, only for valid slugs and known profiles.
     *
     * @return array<string, string>
     */
    public static function assignments(): array
    {
        $profiles = self::profiles();
        $out = [];
        foreach ((array) config('macfood.publication.source_profiles', []) as $slug => $profile) {
            if (! is_string($slug) || ! preg_match(self::SLUG_PATTERN, $slug)) {
                throw new InvalidArgumentException('Invalid source slug in macfood.publication.source_profiles.');
            }
            if (! is_string($profile) || ! isset($profiles[$profile])) {
                throw new InvalidArgumentException("Unknown component profile for source \"{$slug}\" in macfood.publication.source_profiles.");
            }
            $out[$slug] = $profile;
        }

        // Profiles a person assigned with an owner decision file
        // (owner:apply-decisions): stored on the source with who and when.
        // The configuration wins for a slug it names; an unknown profile or
        // a row without a decider is ignored (fail-closed: no profile).
        try {
            $rows = DB::table('bibliographic_sources')->whereNotNull('component_profile')
                ->whereNotNull('component_profile_decided_by')->whereNotNull('component_profile_decided_at')
                ->pluck('component_profile', 'slug');
        } catch (QueryException) {
            $rows = [];
        }
        foreach ($rows as $slug => $profile) {
            if (! isset($out[$slug]) && isset($profiles[$profile]) && preg_match(self::SLUG_PATTERN, (string) $slug)) {
                $out[(string) $slug] = $profile;
            }
        }

        return $out;
    }

    public static function profileOf(?string $slug): ?string
    {
        if ($slug === null) {
            return null;
        }

        return self::assignments()[$slug] ?? null;
    }

    /**
     * @return list<string>|null null when the source has no profile
     */
    public static function requiredFor(?string $slug): ?array
    {
        $profile = self::profileOf($slug);

        return $profile === null ? null : self::profiles()[$profile];
    }

    /**
     * @return list<string>
     */
    public static function components(string $profile): array
    {
        $profiles = self::profiles();
        if (! isset($profiles[$profile])) {
            throw new InvalidArgumentException("Unknown component profile \"{$profile}\".");
        }

        return $profiles[$profile];
    }
}
