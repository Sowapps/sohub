#!/usr/bin/env python3
# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read-only checks on the two paths into the development installation."""
import argparse
from dataclasses import dataclass
from http.client import HTTPConnection, HTTPSConnection, HTTPException
import json
import sys

MCP = 'sohub-mcp.forge.sowapps.com'
ACCOUNT = 'sohub-account.forge.sowapps.com'
RESOURCE = 'https://' + MCP + '/mcp'
ISSUER = 'https://' + ACCOUNT
METADATA = '/.well-known/oauth-protected-resource/mcp'
DISCOVERY = '/.well-known/oauth-authorization-server'
LISTEN = ('127.0.0.1', 18101)
LOCAL = 'http://%s:%d' % LISTEN


@dataclass(frozen=True)
class Observation:
    status: int
    challenge: str
    document: dict


def read(connection, path, headers):
    """No login, redirects, cookies, body logs or caller-supplied destinations."""
    try:
        connection.request('GET', path, headers=headers)
        response = connection.getresponse()
        document = {}
        if response.status == 200 and response.headers.get_content_type() == 'application/json':
            raw = response.read(32769)
            if len(raw) > 32768:
                raise ValueError('Oversized metadata')
            data = json.loads(raw)
            if isinstance(data, dict):
                document = data
        return Observation(response.status, response.getheader('WWW-Authenticate', ''), document)
    finally:
        connection.close()


def ingress(host, path):
    return read(HTTPSConnection(host, timeout=5), path, {})


def installed(host, path):
    return read(HTTPConnection('127.0.0.1', 8101, timeout=5), path,
                {'Host': host, 'X-Forwarded-Proto': 'https'})


def supports(info, key, value):
    return isinstance(info.get(key), list) and value in info[key]


def loopback(host, path):
    return read(HTTPConnection(*LISTEN, timeout=5), path, {})


def checks(endpoint, issuer=ISSUER, resource_origin='https://' + MCP):
    challenge = endpoint(MCP, '/mcp')
    yield 'challenge', challenge, (challenge.status == 401 and
        challenge.challenge == f'Bearer resource_metadata="{resource_origin}{METADATA}"')
    protected = endpoint(MCP, METADATA)
    info = protected.document
    yield 'resource', protected, (protected.status == 200 and info.get('resource') == RESOURCE
        and info.get('authorization_servers') == [issuer] and supports(info, 'scopes_supported', 'mcp'))
    auth = endpoint(ACCOUNT, DISCOVERY)
    info = auth.document
    yield 'issuer', auth, (auth.status == 200 and info.get('issuer') == ISSUER
        and info.get('authorization_endpoint') == ISSUER + '/authorize'
        and info.get('token_endpoint') == issuer + '/token'
        and info.get('revocation_endpoint') == issuer + '/revoke'
        and supports(info, 'code_challenge_methods_supported', 'S256')
        and supports(info, 'grant_types_supported', 'refresh_token'))


def inspect(name, endpoint):
    ok = True
    try:
        private = name == 'loopback'
        observations = checks(endpoint, LOCAL, LOCAL) if private else checks(endpoint)
        for stage, response, ready in observations:
            outcome = 'matched' if ready else 'unusable for machine access'
            print(f'{name} {stage} HTTP {response.status} · {outcome}')
            ok &= ready
    except (OSError, HTTPException, ValueError, RecursionError, TypeError):
        print(f'{name} · unavailable or malformed response')
        return False
    return ok


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    paths = {'installed': installed, 'ingress': ingress, 'loopback': loopback}
    parser.add_argument('path', choices=paths)
    name = parser.parse_args().path
    return 0 if inspect(name, paths[name]) else 1


if __name__ == '__main__':
    sys.exit(main())
