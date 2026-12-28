[![Continuous Integration](https://github.com/concrete5-community/mcp_server/actions/workflows/ci.yml/badge.svg)](https://github.com/concrete5-community/mcp_server/actions/workflows/ci.yml)

# MCP Server

A package for [ConcreteCMS](https://www.concretecms.org/) that lets AI agents, like Claude, work with a website: they can read its pages, files and users, and update its content.

It makes the website a [Model Context Protocol (MCP)](https://modelcontextprotocol.io/) server: every operation of the REST API of Concrete becomes a tool that the AI agents can use.

People sign in with their own Concrete account: the AI agents act with their permissions, and within the scopes that you allow.

## Requirements

- for now, Concrete must be the one of the [`api-roundtrip-v2` branch of mlocati-forks/concretecms](https://github.com/mlocati-forks/concretecms/tree/api-roundtrip-v2): this package needs its changes to the REST API (see below for the websites managed with composer)
- the REST API of Concrete must be enabled, with the "Authorization Code" grant type
- the pretty URLs must be enabled
- the web server must let Concrete answer the requests for the paths starting with `/.well-known/`, and it must pass the `Authorization` header to PHP
- the website should be in the root of its domain: in a subdirectory, the AI agents may not find out how to sign in

### Websites managed with composer

The same branch is available as a repository with the core only: [mlocati-forks/concretecms-core-mine](https://github.com/mlocati-forks/concretecms-core-mine/tree/api-roundtrip-v2).
To use it, the `composer.json` of the website needs:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/mlocati-forks/concretecms-core-mine"
        }
    ],
    "require": {
        "concretecms/core": "dev-api-roundtrip-v2 as 9.5.x-dev"
    }
}
```

## Installation

Without composer:

1. download the `mcp_server-v….zip` file from the [releases page](https://github.com/concrete5-community/mcp_server/releases/latest)
2. extract it in the `packages` directory of the website

With composer:

```sh
composer require concrete5-community/mcp_server
```

Then install the package, in the dashboard or with:

```sh
concrete/bin/concrete c5:package:install mcp_server
```

## Configuration

1. In the dashboard, go to System & Settings > API > Integrations and create an API integration:
   - choose the scopes that the AI agents can use
   - add the redirect URI of the AI agents that will connect (for Claude it's `https://claude.ai/api/mcp/auth_callback`)
   - take note of the Client ID and of the Client Secret
2. Go to System & Settings > API > MCP Server, and choose that API integration.
3. In the same page, check that the requirements are met, and click "Check now".

The MCP server works only with the access tokens of that API integration: until you choose one, it's disabled.

In the same page you can change the path of the MCP server (by default `/ccm/mcp`).

You can also list the IP addresses and the ranges that can use the MCP server, each with a comment of yours: for the other ones it's as if this package weren't installed.
Keep in mind that the AI agents that run in the cloud connect from the IP addresses of their provider, not from the ones of the people using them.

## Connecting an AI agent

Give the people who should use the MCP server:

- its address, displayed in the dashboard page (`https://www.example.com/ccm/mcp`)
- the Client ID and the Client Secret of the API integration

For example, in Claude they add a custom connector with the address as its URL, and they enter the Client ID and the Client Secret where it asks for the OAuth credentials.

When connecting, they are asked to sign in to the website and to approve the scopes.

There's no way for an AI agent to register itself: only who has the Client ID and the Client Secret can connect.

## Tools

The tools are built from the OpenAPI specification of the website, so they include the Express objects that are available in the API.

Some custom tools make the most common jobs easier:

- `get_page_content` reads a page as a document: its HTML and the text in it
- `update_page_content` changes the contents of some blocks of a page, and optionally its properties, in one call. The changes go to a version of the page that is not approved: the visitors see them only when someone approves it

They work through the REST API too, so they need the scopes of the operations they use (`pages:read` for the first one, `pages:update` and `pages:areas:update_block` for the second one).

An AI agent sees only the tools that its scopes allow to use. The `list_unavailable_tools` tool lists the hidden ones, with the scopes they need.

Uploading files isn't possible: a file can be added by passing its contents, an URL to download it from, or the name of a file in the incoming directory.
