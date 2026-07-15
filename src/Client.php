<?php

namespace Drupal\k7zz_keycloak_lib;

use GuzzleHttp\Exception\RequestException;
use Drupal\Component\Utility\EmailValidator;

class Client
{
    public const ERR_USER_EXISTS = -1;
    public const ERR_GROUP_NOT_FOUND = -2;
    public const ERR_CREATE_FAILED = -3;
    public const ERR_CONNECTION = -4;
    public const ERR_MISSING_FIELD = -5;
    public const ERR_EMAIL_INVALID = -6;
    public const ERR_ACCESS_DENIED = -7;

    private $emailVerificationTimespan = 86400; // 1 Tag
    protected $baseUrl;
    protected $realm;
    protected $clientId;
    protected $clientSecret;
    protected $uniqueField;
    protected $wellKnown;
    protected $client;
    protected $token;

    public function __construct($baseUrl, $realm = 'master', $clientId = 'admin-cli', $clientSecret = null, $uniqueField = 'email')
    {
        $baseUrl = rtrim(trim($baseUrl), '/');

        // Prüfen, ob ein Scheme (http/https) vorhanden ist
        if (!preg_match('#^https?://#', $baseUrl)) {
            $baseUrl = 'https://' . $baseUrl;
        }
        $this->baseUrl = $baseUrl;
        $this->realm = $realm;
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->uniqueField = $uniqueField;

        $this->client = \Drupal::httpClient();
        $this->wellKnown = $this->fetchWellKnownConfig();
        $this->token = $this->getToken();
    }

    protected function fetchWellKnownConfig()
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Fetchung well known config.');
        return $this->call("{$this->baseUrl}/realms/{$this->realm}/.well-known/openid-configuration");
    }

    protected function call(
        string $url,
        string $method = "GET",
        array $json = null,
        array $query = null,
        string $body = null,
        bool $getBaseName = false
    ) {
        $url = trim($url);
        if (!preg_match('#^https?://#', $url)) {
            $url = ltrim(trim($url), '/');
            $url = "{$this->baseUrl}/admin/realms/{$this->realm}/{$url}";
        }
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Calling Keycloak API: {method} {url}', ['method' => $method, 'url' => $url]);
        $options = [];
        if ($this->token) {
            $options['headers'] = [
                'Authorization' => "Bearer " . $this->token,
                'Content-Type' => 'application/json',
            ];
        }
        if ($json) {
            $options['json'] = $json;
        }
        if ($query) {
            $options['query'] = $query;
        }
        if ($body) {
            $options['body'] = $body;
        }
        try {
            $response = $this->client->request($method, $url, $options);
            if ($getBaseName) {
                $location = $response->getHeaderLine('Location');
                if ($location) {
                    return basename($location);
                }
            }
            if ($response->getStatusCode() === 204) {
                return 204;
            }
            if ($response->getStatusCode() === 201) {
                return $response->getHeaderLine('Location');
            }
            if ($response->getStatusCode() === 200) {
                return json_decode($response->getBody(), true);
            }
            if ($response->getStatusCode() === 302) {
                return $response->getHeaderLine('Location');
            }
            if ($response->getStatusCode() === 401) {
                \Drupal::logger('k7zz_keycloak_lib')->error('Zugriff verweigert: ' . $response->getBody());
                return self::ERR_ACCESS_DENIED;
            }
            if ($response->getStatusCode() === 403) {
                \Drupal::logger('k7zz_keycloak_lib')->error('Zugriff verweigert: ' . $response->getBody());
                return self::ERR_ACCESS_DENIED;
            }
            if (!empty($response->getBody())) {
                return json_decode($response->getBody(), true);
            }
            return $response->getStatusCode();
        } catch (RequestException $e) {
            if ($e->getResponse() && $e->getResponse()->getStatusCode() === 403) {
                \Drupal::logger('k7zz_keycloak_lib')->error('Zugriff verweigert: ' . $e->getMessage());
                return self::ERR_ACCESS_DENIED;
            }
            \Drupal::logger('k7zz_keycloak_lib')->error('Fehler bei API-Aufruf: ' . $e->getMessage());
            return self::ERR_CONNECTION;
        }
    }

    protected function callSucceeded($callResult): bool
    {
        if (is_int($callResult)) {
            return $callResult > 0 && $callResult < 400;
        }
        return is_array($callResult);
    }

    public function createUser(array $data, $groupName = null): string
    {
        $uid = $this->uniqueField == "uid" && array_key_exists('uid', array: $data)
            && (int) $data['uid'] > 0 ? $data['uid'] : $data['email'];
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Creating User {uid}…', ['uid' => $uid]);

        // Check if user already exists
        if ($this->userExists($uid)) {
            error_log('User already exists: ' . $uid);
            \Drupal::logger('k7zz_keycloak_lib')->warning('User already exists: ' . $uid);
            return self::ERR_USER_EXISTS;
        }

        // Validate email address
        $emailValidator = new EmailValidator();
        if (!$emailValidator->isValid($data['email'])) {
            error_log('Invalid email address: ' . $data['email']);
            \Drupal::logger('k7zz_keycloak_lib')->error('Invalid email address: ' . $data['email']);
            \Drupal::messenger()->addError('❌ Die E-Mail-Adresse ist fehlerhaft.');
            return self::ERR_EMAIL_INVALID;
        }

        // Get names
        $title = $data['title'] ?? '';
        $lastName = $data['lastname'] ?? '';
        $firstName = $data['firstname'] ?? '';

        // Build username — explicit key wins, then uid/email fallback.
        if (!empty($data['username'])) {
            $userName = $data['username'];
        } elseif ($uid) {
            $userName = $uid;
        } elseif ($this->uniqueField === 'uid') {
            if ($firstName && $lastName) {
                $userName = $firstName . '.' . $lastName;
            } elseif ($lastName) {
                $userName = $lastName;
            }
        }
        if (!$userName) {
            $userName = $data['email'];
        }

        // Buid common name
        $cn = $title . ' ';
        if ($firstName && $lastName) {
            $cn .= $firstName . ' ' . $lastName;
        } elseif ($lastName) {
            $cn .= $lastName;
        } else
            $cn = $data['email'];

        // Basis-Attribute
        $attributes = [
            'title'     => $title,
            'fullName'  => $cn,
            'picture'   => $data['photo'] ?? '',
            'sn'        => $lastName,
            'givenName' => $firstName,
        ];
        // Zusätzliche Attribute (z.B. auto-inkrementierte IDs) mergen
        if (!empty($data['attributes']) && is_array($data['attributes'])) {
            $attributes = array_merge($attributes, $data['attributes']);
        }

        // Keycloak erwartet Map<String, List<String>> — alle Werte als Arrays normalisieren
        foreach ($attributes as $k => $v) {
            if (!is_array($v)) {
                $attributes[$k] = [$v];
            }
        }

        $user_data = [
            'username' => $userName,
            'email' => $data['email'],
            'firstName' => $firstName,
            'lastName' => $lastName,
            'enabled' => false,
            'emailVerified' => false,
            'attributes' => $attributes,
            'credentials' => [
                [
                    'type' => 'password',
                    'value' => $data['password'],
                    'temporary' => false,
                ]
            ],
        ];

        $uuid = $this->call("{$this->baseUrl}/admin/realms/{$this->realm}/users", "POST", $user_data, getBaseName: true);
        $err = is_int($uuid) && (int) $uuid < 0;
        if ($err) {
            \Drupal::logger('k7zz_keycloak_lib')->error("Fehler bei der Erstellung des Benutzers {$data['email']}: " . $uuid);
            return $uuid;
        }
        if ($groupName) {
            $groupId = $this->findGroupIdByName($groupName);
            if ($groupId) {
                $this->assignUserToGroup($uuid, $groupId);
            }
        }
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Created user {uid} -> Guid {guid}.', [
                'uid' => $userName,
                'guid' => $uuid
            ]);

        return $uuid;
    }

    public function findUserIdByEmail($email): string
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Searching for user by email {email}.', ['email' => $email]);
        $users = $this->call("users", "GET", query: [
            'email' => $email,
            'exact' => 'true',
        ]);
        if (!empty($users[0]['id']))
            return $users[0]['id'];
        return 0;
    }

    public function findUserId($uidOrEmail): string
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Searching for user by uid or email {uoe}.', ['uoe' => $uidOrEmail]);
        if ($this->uniqueField === 'email') {
            return $this->findUserIdByEmail($uidOrEmail);
        }
        return $this->findUserIdByUsername($uidOrEmail);
    }

    public function findUserIdByUsername($username): string
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Searching for user by username {u}.', ['u' => $username]);
        $users = $this->call("users", "GET", query: [
            'username' => $username,
            'exact'    => 'true',
        ]);
        if (!empty($users[0]['id']))
            return $users[0]['id'];
        return '';
    }

    /**
     * Normalises a raw string into a valid LDAP/Keycloak username:
     * lowercase, common accents replaced, only a-z0-9 . - allowed,
     * no leading/trailing or consecutive separators.
     */
    public static function sanitizeUsername(string $raw): string
    {
        $s = mb_strtolower($raw);
        $s = strtr($s, [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss',
            'à' => 'a',  'á' => 'a',  'â' => 'a',  'ã' => 'a',
            'è' => 'e',  'é' => 'e',  'ê' => 'e',
            'ì' => 'i',  'í' => 'i',  'î' => 'i',
            'ò' => 'o',  'ó' => 'o',  'ô' => 'o',  'õ' => 'o',
            'ù' => 'u',  'ú' => 'u',  'û' => 'u',
            'ý' => 'y',  'ñ' => 'n',  'ç' => 'c',
        ]);
        $s = preg_replace('/[^a-z0-9.\-]/', '.', $s);
        $s = preg_replace('/[.\-]{2,}/', '.', $s);
        return trim($s, '.-');
    }

    /**
     * Returns the first available Keycloak username derived from $base.
     * If $base is taken, tries $base.1, $base.2 … up to $maxTries.
     * Falls back to $base.<random6> if all numeric suffixes are taken.
     */
    public function generateUniqueUsername(string $base, int $maxTries = 99): string
    {
        $base = self::sanitizeUsername($base);

        if (!$this->findUserIdByUsername($base)) {
            return $base;
        }

        for ($i = 1; $i <= $maxTries; $i++) {
            $candidate = "$base.$i";
            if (!$this->findUserIdByUsername($candidate)) {
                return $candidate;
            }
        }

        return $base . '.' . substr(uniqid(), -6);
    }

    public function getToken()
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Gettting token.');
        if (!$this->wellKnown || empty($this->wellKnown['token_endpoint'])) {
            \Drupal::logger('k7zz_keycloak_lib')->error('Token-Endpunkt nicht gefunden.');
            return null;
        }

        $params = [
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientId,
        ];
        if ($this->clientSecret) {
            $params['client_secret'] = $this->clientSecret;
        }

        try {
            $response = $this->client->post($this->wellKnown['token_endpoint'], [
                'headers' => [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                ],
                'form_params' => $params,
            ]);

            $data = json_decode($response->getBody(), true);
            return $data['access_token'] ?? null;

        } catch (RequestException $e) {
            // Ausführlich loggen:
            $errorBody = $e->getResponse()->getBody()->getContents();
            \Drupal::logger('keycloak_client')->error('Token-Fehler: @error', ['@error' => $errorBody]);
            return null;
        }
    }

    protected function userExists($user_id)
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Check if user exists by uid or email {id}.', ['id' => $user_id]);
        return $this->findUserId($user_id) > 0;
    }

    public function findGroupIdByName($groupName)
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Searching for group by name {gn}.', ['gn' => $groupName]);
        $groups = $this->getGroups();
        foreach ($groups as $group) {
            if ($group['name'] === $groupName) {
                return $group['id'];
            }
        }
        return null;
    }

    public function assignUserToGroup($uuid, $ugid)
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Assigning user {uuid} to group {g}.', [
                'uuid' => $uuid,
                'g' => $ugid
            ]);
        $result = $this->call("/users/{$uuid}/groups/{$ugid}", "PUT");

        return $this->callSucceeded($result);
    }

    public function getGroups(): array
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('getting keycloak groups.');

        $result = $this->call("groups");
        if ($this->callSucceeded($result)) {
            return $result;
        }
        \Drupal::logger('k7zz_keycloak_lib')
            ->error('Error getting groups: ' . $result);
        return [];
    }

    public function triggerEmailVerification(string $userId, string $redirectUrl): bool
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Triggering kecloak email validation for user {u}.', ['u' => $userId]);

        return $this->callSucceeded(
            $this->call(
                "users/{$userId}/execute-actions-email",
                "POST",
                query: [
                    'lifespan' => $this->emailVerificationTimespan,
                    'redirect_uri' => $redirectUrl,
                    'client_id' => $this->clientId,
                ],
                body: json_encode(["VERIFY_EMAIL"])
            )
        );
    }

    public function activateUser(string $user_id, bool $triggerSync = true): bool
    {
        \Drupal::logger('k7zz_keycloak_lib')
            ->notice('Activating user {u}.', ['u' => $user_id]);

        $uuid = $this->findUserId($user_id);

        // GET current representation first to preserve existing attributes on PUT.
        $current = $this->call("users/{$uuid}");
        $update  = is_array($current) ? $current : [];
        $update['enabled']       = true;
        $update['emailVerified'] = true;

        $result = $this->callSucceeded(
            $this->call("users/{$uuid}", "PUT", json: $update)
        );

        if ($result && $triggerSync) {
            $result = $this->syncUserStorage();
        }

        return $result;
    }

    public function syncUserStorage(): bool
    {
        // Alle Komponenten abrufen
        $components = $this->call(
            "components",
            query: [
                'type' => 'org.keycloak.storage.UserStorageProvider',
            ]
        );
        $results = [];

        foreach ($components as $component) {
            $id = $component['id'];
            $name = $component['name'];

            $syncUrl = "/user-storage/$id/sync?action=triggerChangedUsersSync";
            $syncR = $this->call(
                $syncUrl,
                method: 'POST',
                json: [
                    'action' => 'triggerChangedUsersSync',
                    'realmId' => $this->realm,
                    'clientId' => $this->clientId,
                    'clientSecret' => $this->clientSecret,
                ]
            );
            if ($this->callSucceeded($syncR)) {
                \Drupal::logger('k7zz_keycloak_lib')
                    ->notice('Syncing user storage for {name} succeeded.', ['name' => $name]);
                $results[$name] = [
                    'status' => 200,
                    'body' => $syncR,
                ];
            }
        }
        return count($results) == count($components);
    }
}
