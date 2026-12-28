<?php

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * @var Concrete\Core\Page\View\PageView $view
 * @var Concrete\Core\Validation\CSRF\Token $token
 * @var Concrete\Core\Form\Service\Form $form
 * @var array[] $requirements
 * @var array[] $clients every item has: identifier, name
 * @var Concrete\Core\Entity\OAuth\Client|null $client
 * @var string $path
 * @var bool $ipFilter
 * @var array[] $allowedIps every item has: range, comment
 * @var string $ip
 * @var bool $ipAllowed
 * @var bool $available
 * @var string[] $redirectUris
 * @var array $checkData
 */

$icons = [
    'ok' => 'fas fa-check text-success',
    'warning' => 'fas fa-exclamation-triangle text-warning',
    'error' => 'fas fa-times text-danger',
];
?>
<form method="post" id="mcp-server-form" v-cloak @submit.prevent="save">
    <div class="alert alert-danger" ref="errors" v-if="errors.length !== 0">
        <div v-for="error in errors">{{ error }}</div>
    </div>

    <fieldset class="mb-4" v-pre>
        <legend><?= t('Requirements') ?></legend>
        <ul class="list-unstyled">
            <?php
            foreach ($requirements as $requirement) {
                ?>
                <li class="mb-1">
                    <i class="<?= $icons[$requirement['state']] ?> fa-fw"></i>
                    <?= h($requirement['message']) ?>
                    <?php
                    if ($requirement['state'] !== 'ok' && isset($requirement['fix'])) {
                        ?>
                        <a href="<?= h(URL::to($requirement['fix'])) ?>"><?= t('Fix it') ?></a>
                        <?php
                    }
                    ?>
                </li>
                <?php
            }
            ?>
        </ul>
    </fieldset>

    <fieldset class="mb-4">
        <legend><?= t('Access') ?></legend>
        <div class="mb-3">
            <?= $form->label('client', t('API integration')) ?>
            <select class="form-select" id="client" v-model="client">
                <option value=""><?= t('** None: the MCP server is disabled') ?></option>
                <option v-for="item in clients" :key="item.identifier" :value="item.identifier">{{ item.name }}</option>
            </select>
            <div class="form-text" v-pre>
                <?= t('The MCP server works only for the people who are given the Client ID and the Client Secret of this API integration, and who can sign in to this website.') ?>
                <?= t('They can use the scopes that the API integration allows, within the permissions of their own user.') ?>
                <a href="<?= h(URL::to('/dashboard/system/api/integrations')) ?>"><?= t('Manage the API integrations') ?></a>
            </div>
        </div>
        <div class="mb-3">
            <?= $form->label('path', t('Path of the MCP server')) ?>
            <input type="text" class="form-control" id="path" v-model.trim="path" required spellcheck="false" pattern="(/[A-Za-z0-9_\-]+)+" title="<?= t('The path must start with a slash, and its parts can only contain letters, digits, dashes and underscores.') ?>" />
            <div class="form-text" v-pre>
                <?= t('The address of the MCP server is the one of this website followed by this path.') ?>
                <?= t('If you change it, the AI agents already configured must be given the new address.') ?>
            </div>
        </div>
        <div class="mb-3">
            <div class="form-check">
                <input type="checkbox" class="form-check-input" id="ipFilter" v-model="ipFilter" />
                <?= $form->label('ipFilter', t('Only these IP addresses can use the MCP server'), ['class' => 'form-check-label']) ?>
            </div>
            <table class="table table-sm table-borderless align-middle mb-1">
                <thead>
                    <tr>
                        <th class="w-50"><?= t('IP address or range') ?></th>
                        <th class="w-50"><?= t('Comment') ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(row, index) in rows" :key="row.id">
                        <td><input type="text" class="form-control font-monospace" v-model="row.range" spellcheck="false" aria-label="<?= t('IP address or range') ?>" /></td>
                        <td><input type="text" class="form-control" v-model="row.comment" maxlength="255" aria-label="<?= t('Comment') ?>" /></td>
                        <td>
                            <button type="button" class="btn btn-link text-danger" :class="{invisible: isEmpty(row)}" @click="rows.splice(index, 1)" title="<?= t('Remove') ?>" aria-label="<?= t('Remove') ?>">
                                <i class="fas fa-times"></i>
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <div class="form-text" v-pre>
                <?= t('IP addresses and ranges, for example %s.', '<code>203.0.113.7</code>, <code>198.51.100.0/24</code>, <code>2001:db8::/32</code>') ?>
                <?= t('The comments are for you only, for example to tell whose an IP address is.') ?>
                <?= t('For the other IP addresses it\'s as if the MCP server did not exist.') ?>
                <?= t('The AI agents that run in the cloud connect from the IP addresses of their provider, not from the ones of the people using them.') ?>
                <?= t('Your IP address is %s.', '<code>' . h($ip) . '</code>') ?>
            </div>
        </div>
    </fieldset>

    <?php
    if ($client !== null) {
        ?>
        <fieldset class="mb-4">
            <legend><?= t('What to configure in the AI agents') ?></legend>
            <div class="alert alert-info" v-if="unsaved">
                <?= t('Save to see the data of the API integration and of the path you chose.') ?>
            </div>
            <div v-show="!unsaved">
                <div v-pre>
                    <div class="mb-3">
                        <label class="form-label" for="mcp-server-endpoint"><?= t('Address of the MCP server') ?></label>
                        <input type="text" class="form-control" id="mcp-server-endpoint" readonly onclick="this.select()" value="<?= h($checkData['endpoint']) ?>" />
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= t('Client ID, Client Secret and scopes') ?></label>
                        <div>
                            <?= t('The Client ID and the scopes are in the page of the API integration.') ?>
                            <?= t('The Client Secret was displayed when the API integration was created: it can\'t be read again.') ?>
                            <a href="<?= h(URL::to('/dashboard/system/api/integrations', 'view_client', $client->getIdentifier())) ?>"><?= t('View the API integration') ?></a>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label"><?= t('Redirect URIs accepted by the API integration') ?></label>
                        <?php
                        if ($redirectUris === []) {
                            ?>
                            <div class="text-danger"><?= t('None: nobody can sign in.') ?></div>
                            <?php
                        } else {
                            ?>
                            <ul class="mb-1">
                                <?php
                                foreach ($redirectUris as $redirectUri) {
                                    ?>
                                    <li><code><?= h($redirectUri) ?></code></li>
                                    <?php
                                }
                                ?>
                            </ul>
                            <?php
                        }
                        ?>
                        <div class="form-text">
                            <?= t('Every AI agent has its own, to be found in its documentation and added to the API integration. For example, Claude uses %s.', '<code>https://claude.ai/api/mcp/auth_callback</code>') ?>
                            <a href="<?= h(URL::to('/dashboard/system/api/integrations', 'edit', $client->getIdentifier())) ?>"><?= t('Edit the API integration') ?></a>
                        </div>
                    </div>
                </div>
            </div>
        </fieldset>
        <?php
    }
    ?>

    <div class="ccm-dashboard-form-actions-wrapper">
        <div class="ccm-dashboard-form-actions">
            <button class="btn btn-primary float-end" type="submit" :disabled="busy"><?= t('Save') ?></button>
        </div>
    </div>
</form>
<?php
if ($client !== null) {
    ?>
    <fieldset class="mb-4">
        <legend><?= t('Check') ?></legend>
        <?php
        if (!$ipAllowed) {
            ?>
            <p class="text-muted"><?= t('The MCP server can\'t be checked from your IP address (%s): it\'s not among the ones that can use it.', h($ip)) ?></p>
            <?php
        } elseif ($available) {
            ?>
            <p><?= t('Check that the web server lets the AI agents reach what they need. The requests start from your browser: this does not tell whether the website can be reached from the internet.') ?></p>
            <button type="button" class="btn btn-secondary" id="mcp-server-check"><?= t('Check now') ?></button>
            <ul class="list-unstyled mt-3" id="mcp-server-check-results"></ul>
            <?php
        } else {
            ?>
            <p class="text-muted"><?= t('The MCP server can be checked once the requirements are met.') ?></p>
            <?php
        }
        ?>
    </fieldset>
    <?php
}
?>
<script>
$(function() {
    'use strict';
    const DATA = <?= json_encode(
        [
            'saveUrl' => (string) $view->action('save'),
            'token' => $token->generate('mcp_server-save'),
            'clients' => $clients,
            'client' => $client === null ? '' : $client->getIdentifier(),
            'path' => $path,
            'ipFilter' => $ipFilter,
            'allowedIps' => $allowedIps,
        ],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
    ) ?>;
    let lastRowId = 0;

    function createRow(range, comment) {
        return {id: ++lastRowId, range, comment};
    }

    Concrete.Vue.activateContext('cms', function(Vue, config) {
        new Vue({
            el: '#mcp-server-form',
            data() {
                return {
                    clients: DATA.clients,
                    client: DATA.clients.some((item) => item.identifier === DATA.client) ? DATA.client : '',
                    path: DATA.path,
                    ipFilter: DATA.ipFilter,
                    rows: DATA.allowedIps.map((row) => createRow(row.range, row.comment)),
                    busy: false,
                    errors: [],
                };
            },
            computed: {
                // What's displayed about the AI agents is about the saved values
                unsaved() {
                    return this.client !== DATA.client || this.path !== DATA.path;
                },
            },
            watch: {
                rows: {
                    deep: true,
                    immediate: true,
                    // There's always an empty row where to type a new IP address
                    handler() {
                        if (!this.rows.some(this.isEmpty)) {
                            this.rows.push(createRow('', ''));
                        }
                    },
                },
            },
            methods: {
                isEmpty(row) {
                    return row.range.trim() === '' && row.comment.trim() === '';
                },
                async save() {
                    if (this.busy) {
                        return;
                    }
                    this.busy = true;
                    this.errors = [];
                    try {
                        await ConcreteFetch.json(DATA.saveUrl, {
                            method: 'POST',
                            body: {
                                ccm_token: DATA.token,
                                client: this.client,
                                path: this.path,
                                ipFilter: this.ipFilter ? 1 : 0,
                                allowedIps: this.rows.filter((row) => !this.isEmpty(row)).map((row) => ({range: row.range, comment: row.comment})),
                            },
                        });
                    } catch (e) {
                        this.errors = e.responseData && Array.isArray(e.responseData.errors) && e.responseData.errors.length !== 0 ? e.responseData.errors : [e.message];
                        this.busy = false;
                        this.$nextTick(() => this.$refs.errors.scrollIntoView({block: 'center'}));
                        return;
                    }
                    window.location.reload();
                },
            },
        });
    });
});
</script>
<?php
if ($client !== null && $available && $ipAllowed) {
    $checkData['icons'] = $icons;
    $checkData['i18n'] = [
        'wrongOrigin' => t('You are not browsing the website at its canonical URL (%s): the browser may block the requests.'),
        'failed' => t('%1$s: the request failed (%2$s).'),
        'status' => t('%1$s: expected the HTTP status %2$s, received %3$s.'),
        'endpointOk' => t('The MCP server asks to sign in, and tells where the instructions are.'),
        'endpointNoPointer' => t('The MCP server does not tell where the sign-in instructions are: the web server may be removing the WWW-Authenticate header from the responses.'),
        'authorizationOk' => t('The web server passes the Authorization header to PHP.'),
        'authorizationLost' => t('The web server does not pass the Authorization header to PHP: every access token would be refused.'),
        'resourceOk' => t('The description of the MCP server can be read.'),
        'resourceWrong' => t('%s: the contents are not the expected ones.'),
        'serverOk' => t('The sign-in instructions can be read at %s'),
        'serverSkipped' => t('%1$s can\'t be read (%2$s).'),
        'serverMissing' => t('The sign-in instructions can\'t be read at any of the addresses where the AI agents look for them: the web server may be blocking the paths starting with /.well-known'),
    ];
    ?>
    <script>
    (function() {
        'use strict';
        const DATA = <?= json_encode($checkData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const button = document.getElementById('mcp-server-check');
        const results = document.getElementById('mcp-server-check-results');

        function format(text, ...values) {
            return text.replace(/%(?:(\d)\$)?s/g, (_, index) => values[index ? index - 1 : 0]);
        }

        function report(state, message) {
            const li = document.createElement('li');
            li.className = 'mb-1';
            const icon = document.createElement('i');
            icon.className = DATA.icons[state] + ' fa-fw';
            li.append(icon, ' ', message);
            results.append(li);
        }

        async function request(url, options) {
            try {
                return await fetch(url, Object.assign({credentials: 'omit', cache: 'no-store', redirect: 'error'}, options));
            } catch (e) {
                return e;
            }
        }

        function post(headers) {
            return request(DATA.endpoint, {method: 'POST', headers: Object.assign({'Content-Type': 'application/json'}, headers), body: '{}'});
        }

        async function checkEndpoint() {
            const response = await post({});
            if (response instanceof Error) {
                report('error', format(DATA.i18n.failed, DATA.endpoint, response.message));
                return;
            }
            if (response.status !== 401) {
                report('error', format(DATA.i18n.status, DATA.endpoint, 401, response.status));
                return;
            }
            if ((response.headers.get('WWW-Authenticate') || '').includes('resource_metadata="' + DATA.resourceMetadata + '"')) {
                report('ok', DATA.i18n.endpointOk);
            } else {
                report('error', DATA.i18n.endpointNoPointer);
            }
        }

        async function checkAuthorizationHeader() {
            // Not a token: what matters is whether PHP sees it and refuses it
            const response = await post({Authorization: 'Bearer mcp-server-check'});
            if (response instanceof Error || response.status !== 401) {
                return;
            }
            if ((response.headers.get('WWW-Authenticate') || '').includes('error="invalid_token"')) {
                report('ok', DATA.i18n.authorizationOk);
            } else {
                report('error', DATA.i18n.authorizationLost);
            }
        }

        async function readJson(url) {
            const response = await request(url, {});
            if (response instanceof Error) {
                return response.message;
            }
            if (response.status !== 200) {
                return 'HTTP ' + response.status;
            }
            try {
                return await response.json();
            } catch (e) {
                return e.message;
            }
        }

        async function checkResourceMetadata() {
            const data = await readJson(DATA.resourceMetadata);
            if (typeof data === 'string') {
                report('error', format(DATA.i18n.failed, DATA.resourceMetadata, data));
            } else if (data.resource !== DATA.endpoint || !Array.isArray(data.authorization_servers) || data.authorization_servers[0] !== DATA.issuer) {
                report('error', format(DATA.i18n.resourceWrong, DATA.resourceMetadata));
            } else {
                report('ok', DATA.i18n.resourceOk);
            }
        }

        async function checkAuthorizationServerMetadata() {
            // The AI agents stop at the first address that works
            for (const url of DATA.authorizationServerMetadata) {
                const data = await readJson(url);
                if (typeof data !== 'string' && data.issuer === DATA.issuer && data.authorization_endpoint && data.token_endpoint) {
                    report('ok', format(DATA.i18n.serverOk, url));
                    return;
                }
                report('warning', format(DATA.i18n.serverSkipped, url, typeof data === 'string' ? data : 'issuer'));
            }
            report('error', DATA.i18n.serverMissing);
        }

        button.addEventListener('click', async () => {
            button.disabled = true;
            results.replaceChildren();
            try {
                if (window.location.origin !== DATA.origin) {
                    report('warning', format(DATA.i18n.wrongOrigin, DATA.origin));
                }
                await checkEndpoint();
                await checkAuthorizationHeader();
                await checkResourceMetadata();
                await checkAuthorizationServerMetadata();
            } finally {
                button.disabled = false;
            }
        });
    })();
    </script>
    <?php
}
