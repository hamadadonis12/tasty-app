<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use GuzzleHttp\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\Test;
use Sentry\DataCollection\DataCollectionPolicy;
use Sentry\DataCollection\HttpBodyCollector;
use Sentry\DataCollection\HttpHeaderCollector;
use Sentry\DataCollection\HttpMessageType;
use Sentry\Options;
use Sentry\State\HubInterface;
use Tests\TestCase;

/**
 * Error reports carry no request body and no credentials (security review
 * 13 Dec 2026). With the Sentry package's defaults a request that failed
 * with an error had its JSON body - password, one-time code, phone number,
 * address - attached to the report.
 */
final class SentryPrivacyTest extends TestCase
{
    private function sentryOptions(): Options
    {
        $options = $this->app->make(HubInterface::class)->getClient()?->getOptions();
        $this->assertNotNull($options, 'The Sentry client is set up from config/sentry.php');

        return $options;
    }

    private function signInRequest(): ServerRequest
    {
        $body = json_encode(['phone' => '+243810000001', 'password' => 'correct horse battery', 'code' => '123456'], JSON_THROW_ON_ERROR);

        return (new ServerRequest('POST', 'https://api.example/api/v1/auth/login', [
            'Content-Type' => 'application/json',
            'Content-Length' => (string) strlen($body),
            'Authorization' => 'Bearer 1|secret-token',
        ], $body))->withParsedBody(json_decode($body, true));
    }

    #[Test]
    public function the_body_of_a_failed_request_is_not_sent(): void
    {
        $options = $this->sentryOptions();
        $this->assertSame('none', $options->getMaxRequestBodySize());

        // The very call Sentry's RequestIntegration makes for an error event.
        $policy = DataCollectionPolicy::fromOptions($options);
        $this->assertNull(HttpBodyCollector::collectServerRequest($policy, $this->signInRequest()));

        // What the package's default did: the password went with the report.
        $default = DataCollectionPolicy::fromOptions(new Options(['max_request_body_size' => 'medium']));
        $sent = HttpBodyCollector::collectServerRequest($default, $this->signInRequest());
        $this->assertIsArray($sent);
        $this->assertSame('correct horse battery', $sent['password']);
    }

    #[Test]
    public function no_address_cookie_or_token_is_sent(): void
    {
        $options = $this->sentryOptions();
        $this->assertFalse($options->shouldSendDefaultPii());

        $policy = DataCollectionPolicy::fromOptions($options);
        $this->assertFalse($policy->shouldCollectUserInfo());

        $headers = HttpHeaderCollector::collect($policy, HttpMessageType::incomingRequest(), $this->signInRequest()->getHeaders());
        $this->assertStringNotContainsString('secret-token', (string) json_encode($headers));
    }
}
