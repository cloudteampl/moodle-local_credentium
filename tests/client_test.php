<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Unit tests for requesting a credential.
 *
 * @package    local_credentium
 * @category   test
 * @copyright  2026 CloudTeam Sp. z o.o.
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_credentium;

use local_credentium\local\approval;

/**
 * Tests for {@see \local_credentium\api\client}.
 *
 * @covers \local_credentium\api\client
 */
final class client_test extends \advanced_testcase {
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest(true);
    }

    public function test_a_credential_is_requested_from_the_issue_request_endpoint(): void {
        $client = $this->make_client(202, ['status' => 'processing', 'issueRequestId' => 'rq-1']);

        $result = $this->issue($client);

        $this->assertSame('POST', $client->requests[0]['method']);
        // The configured URL ends in /api.
        $this->assertSame('https://api.example.com/api/credential-issue-requests', $client->requests[0]['url']);
        $this->assertSame('tmpl-1', json_decode($client->requests[0]['body'])->credentialTemplateId);
        $this->assertSame('rq-1', $result->credential_id);
        $this->assertNull($result->approval);
    }

    public function test_a_request_that_waits_for_approval_says_so(): void {
        $client = $this->make_client(202, [
            'status' => 'processing',
            'issueRequestId' => 'rq-1',
            'approval' => [
                'state' => 'pending',
                'requestedAt' => '2026-12-04T10:00:00Z',
                'expiresAt' => '2026-12-18T09:00:00Z',
                'decidedAt' => null,
            ],
        ]);

        $result = $this->issue($client);

        $this->assertSame(approval::PENDING, $result->approval->state);
        $this->assertSame(gmmktime(9, 0, 0, 12, 18, 2026), $result->approval->expires);
    }

    public function test_an_answer_without_an_id_leaves_the_outcome_open(): void {
        $this->expectExceptionMessage(get_string('error:noanswer', 'local_credentium'));
        $this->issue($this->make_client(202, ['status' => 'processing']));
    }

    public function test_the_reason_for_a_refusal_reaches_the_report(): void {
        $client = $this->make_client(400, [
            'error' => 'Insufficient credits to issue.',
            'errorCode' => 'validation_failed',
        ]);

        $this->expectExceptionMessage('Insufficient credits to issue.');
        $this->issue($client);
    }

    public function test_templates_come_from_the_cache_until_they_are_refreshed(): void {
        $client = $this->make_client(200, [['id' => 't1', 'title' => 'Old']]);
        $client->get_templates();
        $client->get_templates();
        $this->assertCount(1, $client->requests);

        $changed = $this->make_client(200, [['id' => 't1', 'title' => 'New'], ['id' => 't2', 'title' => 'Second']]);
        $changed->get_templates(true);

        $this->assertCount(1, $changed->requests);
        $this->assertSame(['New', 'Second'], array_column($changed->get_templates(), 'title'));
    }

    public function test_the_global_key_is_never_sent_to_another_address(): void {
        set_config('apiurl', 'https://global.example.com/api', 'local_credentium');
        local_credentium_set_global_apikey('global.key');

        // A category with an address of its own, whose key is missing.
        $client = $this->make_client(200, [], 'https://tenant.example.com/api', '');
        $client->get_templates();

        $this->assertStringStartsWith('https://global.example.com/', $client->requests[0]['url']);
        $this->assertContains('API-KEY: global.key', $client->requests[0]['headers']);
    }

    public function test_nothing_the_api_answers_is_printed(): void {
        // Templates are fetched while a page is being built.
        $client = $this->make_client(404, ['error' => 'Not here']);
        ob_start();
        try {
            $client->get_templates();
            $this->fail('A failed request must be reported');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('Not here', $e->getMessage());
            $this->assertStringContainsString('HTTP Code: 404', $e->debuginfo);
        } finally {
            $output = ob_get_clean();
        }
        $this->assertSame('', $output);
    }

    /**
     * Request one credential.
     *
     * @param \local_credentium\api\client $client Client under test.
     * @return \stdClass
     */
    private function issue(\local_credentium\api\client $client): \stdClass {
        $user = (object) ['id' => 1, 'email' => 'a@example.com', 'firstname' => 'A', 'lastname' => 'B'];
        return $client->issue_credential('tmpl-1', $user, new \stdClass());
    }

    /**
     * Build a client that answers every call the same way and records what it was asked.
     *
     * @param int $httpcode Status to answer with.
     * @param array $body Response body.
     * @param string $apiurl Configured address.
     * @param string $apikey Configured key.
     * @return \local_credentium\api\client
     */
    private function make_client(
        int $httpcode,
        array $body,
        string $apiurl = 'https://api.example.com/api',
        string $apikey = 'pub.key'
    ) {
        return new class ($httpcode, $body, $apiurl, $apikey) extends \local_credentium\api\client {
            /** @var array[] Captured requests. */
            public array $requests = [];
            /** @var int Status to answer with. */
            private int $httpcode;
            /** @var array Response body. */
            private array $body;

            /**
             * Configure the canned answer.
             *
             * @param int $httpcode Status to answer with.
             * @param array $body Response body.
             * @param string $apiurl Configured address.
             * @param string $apikey Configured key.
             */
            public function __construct(int $httpcode, array $body, string $apiurl, string $apikey) {
                parent::__construct($apiurl, $apikey);
                $this->httpcode = $httpcode;
                $this->body = $body;
            }

            /**
             * Record the request and return the canned answer.
             *
             * @param string $method HTTP method.
             * @param string $url Request URL.
             * @param string[] $headers Request headers.
             * @param string|null $body Request body.
             * @return array [http_code, response_body, curl_info]
             */
            protected function raw_request(string $method, string $url, array $headers, ?string $body): array {
                $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
                return [$this->httpcode, json_encode($this->body), []];
            }
        };
    }
}
