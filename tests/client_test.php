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

    public function test_an_answer_without_an_id_is_a_failure(): void {
        $this->expectException(\moodle_exception::class);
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

    /**
     * Request one credential, swallowing the client's trace output.
     *
     * @param \local_credentium\api\client $client Client under test.
     * @return \stdClass
     */
    private function issue(\local_credentium\api\client $client): \stdClass {
        $user = (object) ['id' => 1, 'email' => 'a@example.com', 'firstname' => 'A', 'lastname' => 'B'];
        ob_start();
        try {
            return $client->issue_credential('tmpl-1', $user, new \stdClass());
        } finally {
            ob_end_clean();
        }
    }

    /**
     * Build a client that answers every call the same way and records what it was asked.
     *
     * @param int $httpcode Status to answer with.
     * @param array $body Response body.
     * @return \local_credentium\api\client
     */
    private function make_client(int $httpcode, array $body) {
        return new class ($httpcode, $body) extends \local_credentium\api\client {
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
             */
            public function __construct(int $httpcode, array $body) {
                parent::__construct('https://api.example.com/api', 'pub.key');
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
                $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body];
                return [$this->httpcode, json_encode($this->body), []];
            }
        };
    }
}
