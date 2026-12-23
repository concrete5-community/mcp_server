<?php

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * @var Concrete\Core\Page\View\PageView $view
 * @var Concrete\Core\Validation\CSRF\Token $token
 * @var Concrete\Core\Form\Service\Form $form
 * @var array[] $requirements
 * @var array<string, string> $clients
 * @var Concrete\Core\Entity\OAuth\Client|null $client
 * @var string $path
 * @var bool $ipFilter
 * @var string $allowedIps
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
<form method="post" action="<?= h($view->action('save')) ?>">
    <?php $token->output('mcp_server-save') ?>

    <fieldset class="mb-4">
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
            <?= $form->select('client', ['' => t('** None: the MCP server is disabled')] + $clients, $client === null ? '' : $client->getIdentifier()) ?>
            <div class="form-text">
                <?= t('The MCP server works only for the people who are given the Client ID and the Client Secret of this API integration, and who can sign in to this website.') ?>
                <?= t('They can use the scopes that the API integration allows, within the permissions of their own user.') ?>
                <a href="<?= h(URL::to('/dashboard/system/api/integrations')) ?>"><?= t('Manage the API integrations') ?></a>
            </div>
        </div>
        <div class="mb-3">
            <?= $form->label('path', t('Path of the MCP server')) ?>
            <?= $form->text('path', $path, [
                'required' => 'required',
                'spellcheck' => 'false',
                'pattern' => '(/[A-Za-z0-9_\-]+)+',
                'title' => t('The path must start with a slash, and its parts can only contain letters, digits, dashes and underscores.'),
            ]) ?>
            <div class="form-text">
                <?= t('The address of the MCP server is the one of this website followed by this path.') ?>
                <?= t('If you change it, the AI agents already configured must be given the new address.') ?>
            </div>
        </div>
        <div class="mb-3">
            <div class="form-check">
                <?= $form->checkbox('ipFilter', '1', $ipFilter) ?>
                <?= $form->label('ipFilter', t('Only these IP addresses can use the MCP server'), ['class' => 'form-check-label']) ?>
            </div>
            <?= $form->textarea('allowedIps', $allowedIps, ['rows' => '3', 'spellcheck' => 'false']) ?>
            <div class="form-text">
                <?= t('IP addresses and ranges separated by spaces, for example %s.', '<code>203.0.113.7 198.51.100.0/24 2001:db8::/32</code>') ?>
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
            <div class="alert alert-info d-none" id="mcp-server-agents-unsaved">
                <?= t('Save to see the data of the API integration and of the path you chose.') ?>
            </div>
            <div id="mcp-server-agents-data">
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
        </fieldset>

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

    <div class="ccm-dashboard-form-actions-wrapper">
        <div class="ccm-dashboard-form-actions">
            <button class="btn btn-primary float-end" type="submit"><?= t('Save') ?></button>
        </div>
    </div>
</form>
<?php
if ($client !== null) {
    ?>
    <script>
    (function() {
        'use strict';
        const SAVED = <?= json_encode(['client' => $client->getIdentifier(), 'path' => $path], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const client = document.getElementById('client');
        const path = document.getElementById('path');

        // What's displayed is about the saved values
        function update() {
            const unsaved = client.value !== SAVED.client || path.value !== SAVED.path;
            document.getElementById('mcp-server-agents-unsaved').classList.toggle('d-none', !unsaved);
            document.getElementById('mcp-server-agents-data').classList.toggle('d-none', unsaved);
        }

        client.addEventListener('change', update);
        path.addEventListener('input', update);
        update();
    })();
    </script>
    <?php
}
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
