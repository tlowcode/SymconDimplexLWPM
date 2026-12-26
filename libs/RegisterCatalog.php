<?php

declare(strict_types=1);

final class RegisterCatalog
{
    private string $dataDir;

    public function __construct(?string $dataDir = null)
    {
        $this->dataDir = $dataDir ?? (__DIR__ . '/data');
    }

    /**
     * @return array<string, mixed>
     */
    public function loadIndex(): array
    {
        return $this->readJson($this->dataDir . '/profiles.json');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listProfiles(): array
    {
        $index = $this->loadIndex();
        $profiles = $index['profiles'] ?? [];
        if (!is_array($profiles)) {
            throw new RuntimeException('profiles.json does not contain a profiles list.');
        }

        return array_values($profiles);
    }

    /**
     * @return array<string, mixed>
     */
    public function loadProfile(string $profileId): array
    {
        foreach ($this->listProfiles() as $profile) {
            if (($profile['id'] ?? '') === $profileId) {
                $file = (string) ($profile['file'] ?? '');
                if ($file === '') {
                    throw new RuntimeException('Profile ' . $profileId . ' has no data file.');
                }

                $data = $this->readJson($this->dataDir . '/' . $file);
                $data['id'] = $profileId;
                $data['meta'] = $profile;

                return $data;
            }
        }

        throw new InvalidArgumentException('Unknown WPM profile: ' . $profileId);
    }

    /**
     * @param array<string, mixed> $profile
     * @param array<string, bool> $enabledGroups
     * @return list<array<string, mixed>>
     */
    public function registersForGroups(array $profile, array $enabledGroups): array
    {
        $registers = $profile['registers'] ?? [];
        if (!is_array($registers)) {
            return [];
        }

        $selected = [];
        foreach ($registers as $register) {
            if (!is_array($register)) {
                continue;
            }
            $group = (string) ($register['group'] ?? '');
            if ($group !== '' && array_key_exists($group, $enabledGroups) && $enabledGroups[$group] === false) {
                continue;
            }
            $selected[] = $register;
        }

        return $selected;
    }

    /**
     * @param array<string, mixed> $profile
     * @return array<string, mixed>|null
     */
    public function findByIdent(array $profile, string $ident): ?array
    {
        foreach ($profile['registers'] ?? [] as $register) {
            if (is_array($register) && ($register['ident'] ?? '') === $ident) {
                return $register;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultGroups(array $profile): array
    {
        $groups = $profile['groups'] ?? [];
        $enabled = [];
        if (!is_array($groups)) {
            return $enabled;
        }

        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }
            $enabled[(string) $group['id']] = (bool) ($group['defaultEnabled'] ?? false);
        }

        return $enabled;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $path): array
    {
        if (!is_file($path)) {
            throw new RuntimeException('Missing data file: ' . $path);
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Unable to read data file: ' . $path);
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid JSON in data file: ' . $path);
        }

        return $decoded;
    }
}
