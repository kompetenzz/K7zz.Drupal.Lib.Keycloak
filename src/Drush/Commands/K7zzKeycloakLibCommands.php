<?php

namespace Drupal\k7zz_keycloak_lib\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Core\Utility\Token;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

use Drupal\k7zz_keycloak_lib\Client;

final class K7zzKeycloakLibCommands extends DrushCommands
{

    use AutowireTrait;

    private $_client;

    /**
     * Constructs a K7zzKeycloakLibCommands object.
     */
    public function __construct(
        private readonly Token $token,
    ) {
        parent::__construct();
    }

    /**
     * Connects to Keycloak.
     *
     * @param string $base_url Die Base-URL von Keycloak
     * @param string $realm Der Realm
     * @param string $client_id Der Client-ID
     * @param string $client_secret Der Secret
     * @return string token
     */
    #[CLI\Command(name: 'k7zz:keycloak:connect', aliases: ['kkc'])]
    #[CLI\Argument(name: 'base_url', description: 'KEycloak instance address')]
    #[CLI\Argument(name: 'realm', description: 'keycloak realm, may be master')]
    #[CLI\Argument(name: 'client_id', description: 'client id setup in keycloak')]
    #[CLI\Argument(name: 'client_secret', description: 'very secret secret')]
    #[CLI\Option(name: 'unique-field', description: 'Uise "uid" or "email"(*) als id field')]
    #[CLI\Usage(name: 'k7zz:keycloak:connect kc.example.org master admin-cli s0verylongs3cr3t', description: 'Usage description')]
    public function connect(
        string $base_url,
        string $realm,
        string $client_id,
        string $client_secret,
        string $uniqueField = "email"
    ): void {
        $this->output()->writeln("🔧 Connecting to $base_url");

        $this->_client = new Client(baseUrl: $base_url, realm: $realm, clientId: $client_id, clientSecret: $client_secret, uniqueField: $uniqueField);

        $this->output()->writeln('✅ Connected.');
    }

    /**
     * Get realm groups from Keycloak.
     *
     * @param string $base_url Die Base-URL von Keycloak
     * @param string $realm Der Realm
     * @param string $client_id Der Client-ID
     * @param string $client_secret Der Secret
     * @return string groups
     */
    #[CLI\Command(name: 'k7zz:keycloak:groups', aliases: ['kkg'])]
    #[CLI\Argument(name: 'base_url', description: 'KEycloak instance address')]
    #[CLI\Argument(name: 'realm', description: 'keycloak realm, may be master')]
    #[CLI\Argument(name: 'client_id', description: 'client id setup in keycloak')]
    #[CLI\Argument(name: 'client_secret', description: 'very secret secret')]
    #[CLI\Usage(name: 'k7zz:keycloak:groups kc.example.org master admin-cli s0verylongs3cr3t', description: 'Usage description')]
    public function getGroups(
        string $base_url,
        string $realm,
        string $client_id,
        string $client_secret
    ): void {
        $this->output()->writeln("🔧 Getting groups from to $base_url");
        $this->connect($base_url, $realm, $client_id, $client_secret);

        print_r($this->_client->getGroups());
    }

    /**
     * Creates user in Keycloak.
     *
     * @command keycloak:create-user
     * @aliases kkc
     *
     * @param string $base_url Die Base-URL von Keycloak
     * @param string $realm Der Realm
     * @param string $client_id Der Client-ID
     * @param string $client_secret Der Secret
     * @param string $email E-Mail
     * @param string $password Passwort
     * @option uid username
     * @option group Gruppenname
     */
    #[CLI\Command(name: 'k7zz:keycloak:create-user', aliases: ['kku'])]
    #[CLI\Argument(name: 'base_url', description: 'KEycloak instance address')]
    #[CLI\Argument(name: 'realm', description: 'keycloak realm, may be master')]
    #[CLI\Argument(name: 'client_id', description: 'client id setup in keycloak')]
    #[CLI\Argument(name: 'client_secret', description: 'very secret secret')]
    #[CLI\Argument(name: 'email', description: 'email address of user to be created')]
    #[CLI\Argument(name: 'password', description: 'password for user to be created')]
    #[CLI\Option(name: 'uid', description: 'username/uid for user to be created')]
    #[CLI\Option(name: 'unique-field', description: 'Uise "uid" or "email"(*) als id field')]
    #[CLI\Option(name: 'title', description: 'Formal title of person to be created')]
    #[CLI\Option(name: 'lastname', description: 'Lastname of user to be created')]
    #[CLI\Option(name: 'firstname', description: 'Firstname of user to be created')]
    #[CLI\Option(name: 'photo', description: 'URL of a picture of user to be created')]
    #[CLI\Option(name: 'group', description: 'Group to assign')]
    #[CLI\Usage(name: 'k7zz:keycloak:create-user kc.example.org master admin-cli s0verylongs3cr3t [options]',
        description: 'Usage description')]
    public function createUser(
        string $base_url,
        string $realm,
        string $client_id,
        string $client_secret,
        string $email,
        string $password,
        $options = [
            'uid' => NULL,
            'unique-field' => 'email',
            'group' => NULL,
            'title' => NULL,
            'lastname' => NULL,
            'firstname' => NULL,
            'photo' => NULL
        ]
    ) {
        $this->output()->writeln("🔧 Calling $base_url to createUser");
        $uniqueField = $options['unique-field'] ?? 'email';
        $this->connect($base_url, $realm, $client_id, $client_secret, uniqueField: $uniqueField);

        $data = [
            'email' => $email,
            'password' => $password
        ];
        if ($options['uid'])
            $data['uid'] = $options['uid'];
        if ($options['firstname'])
            $data['firstname'] = $options['firstname'];
        if ($options['lastname'])
            $data['lastname'] = $options['lastname'];
        if ($options['title'])
            $data['title'] = $options['title'];
        if ($options['photo'])
            $data['photo'] = $options['photo'];

        $uuid = $this->_client->createUser($data);
        $err = is_int($uuid) && (int) $uuid < 0;
        if ($err) {
            $this->output->writeln('❌ Error on creation.');
            return;
        }
        if ($options['group']) {
            foreach (explode(',', $options['group']) as $group) {
                $group = trim($group);
                if (empty($group))
                    continue;
                $ugid = $this->_client->findGroupIdByName($group);
                if (empty($ugid)) {
                    $this->output()->writeln("❌ Group '{$group}' not found.");
                    continue;
                }
                if ($this->_client->assignUserToGroup($uuid, $ugid)) {
                    $this->output()->writeln("✅ Group '{$group}' assigned.");
                } else {
                    $this->output()->writeln("❌ Error on assigning '{$group}'.");
                }
            }
        }

        $this->output()->writeln('✅ User created. Guid: ' . $uuid);
    }

    /** 
     * Activate user by user id
     * 
     */
    #[CLI\Command(name: 'k7zz:keycloak:activate-user', aliases: ['kka'])]
    #[CLI\Argument(name: 'base_url', description: 'KEycloak instance address')]
    #[CLI\Argument(name: 'realm', description: 'keycloak realm, may be master')]
    #[CLI\Argument(name: 'client_id', description: 'client id setup in keycloak')]
    #[CLI\Argument(name: 'client_secret', description: 'very secret secret')]
    #[CLI\Argument(name: 'uid', description: 'user id to be activated')]
    #[CLI\Option(name: 'trigger-sync', description: 'sync user federation')]
    public function activateUser(
        string $base_url,
        string $realm,
        string $client_id,
        string $client_secret,
        string $uid,
        $options = [
            'triggerSync' => true
        ],
    ): void {
        $this->output()->writeln("🔧 Calling $base_url to activateUser");
        $this->connect($base_url, $realm, $client_id, $client_secret);

        if ($this->_client->activateUser($uid, $options['triggerSync'])) {
            $this->output()->writeln('✅ User activated.');
        } else {
            $this->output()->writeln('❌ Error on activation.');
        }
    }
}
