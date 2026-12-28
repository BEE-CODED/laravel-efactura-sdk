<?php

declare(strict_types=1);

namespace BeeCoded\EFacturaSdk\Contracts;

use BeeCoded\EFacturaSdk\Data\Auth\AuthUrlSettingsData;
use BeeCoded\EFacturaSdk\Data\Auth\OAuthTokensData;
use BeeCoded\EFacturaSdk\Exceptions\AuthenticationException;

/**
 * Interface for ANAF OAuth 2.0 authentication.
 *
 * Handles the OAuth flow for ANAF e-Factura system, including:
 * - Building authorization URLs
 * - Exchanging authorization codes for tokens
 * - Refreshing access tokens
 *
 * Sandbox uses ANAF's shared OAuth service and keeps the configured callback URI.
 * A refresh can rotate real credentials, so use a separate grant for development.
 */
interface AnafAuthenticatorInterface
{
    /**
     * Build the OAuth authorization URL for redirecting users to ANAF login.
     *
     * @param  AuthUrlSettingsData|null  $settings  Optional settings including scope and state data
     * @return string The full authorization URL
     *
     * @throws AuthenticationException For missing OAuth configuration or a disallowed sandbox endpoint (code 0)
     */
    public function getAuthorizationUrl(?AuthUrlSettingsData $settings = null): string;

    /**
     * Exchange an authorization code for access and refresh tokens.
     *
     * @param  string  $code  The authorization code received from ANAF callback
     * @return OAuthTokensData The token data containing access and refresh tokens
     *
     * @throws AuthenticationException If exchange fails. Missing configuration or a blocked sandbox endpoint gives code 0.
     */
    public function exchangeCodeForToken(#[\SensitiveParameter] string $code): OAuthTokensData;

    /**
     * Refresh an expired access token using a refresh token.
     *
     * @param  string  $refreshToken  The refresh token to use
     * @return OAuthTokensData New token data with refreshed access token
     *
     * @throws AuthenticationException If refresh fails. Missing configuration or a blocked sandbox endpoint gives code 0.
     */
    public function refreshAccessToken(#[\SensitiveParameter] string $refreshToken): OAuthTokensData;

    /**
     * Decode the state parameter returned from OAuth callback.
     *
     * IMPORTANT: For CSRF protection, you MUST validate the state parameter
     * in your OAuth callback handler. The decoded state should match
     * what you originally provided to getAuthorizationUrl(): compare the decoded
     * token with hash_equals against the server-side copy, which also holds the company.
     * The README's OAuth steps show the whole callback.
     *
     * @param  string  $encodedState  The base64-encoded state from the callback
     * @return array<string, mixed> The decoded state data
     *
     * @throws AuthenticationException When the state cannot be decoded
     */
    public function decodeState(string $encodedState): array;
}
