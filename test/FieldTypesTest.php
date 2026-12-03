<?php

namespace ZeroBounce\Tests;

use PHPUnit\Framework\TestCase;
use ZeroBounce\SDK\ZBApiException;
use ZeroBounce\SDK\ZBResponse;
use ZeroBounce\SDK\ZBValidateOptions;

require_once __DIR__ . '/RequestSweep.php';
require_once __DIR__ . '/TransportGuardsTest.php';

/**
 * E7: field types are part of the response shape (standard.md). On a typed
 * call a field of the wrong JSON type, or a required field that is missing,
 * is an API error with status 200: never coerced or defaulted. null is fine
 * for optional fields; every documented example response still parses.
 * E2: a 200 dead-key body is an error with status 200 on every call.
 */
class FieldTypesTest extends TestCase
{
    use RequestSweep;

    /** Calls that return the API's JSON as is (raw-JSON calls are exempt). */
    private static $rawCalls = array(
        'addFilter', 'deleteFilter', 'listFilters', 'listS3Files',
        'getInboxPlacementProviders', 'getInboxPlacementTestTypes', 'createInboxPlacementTest',
        'getInboxPlacementTest', 'listInboxPlacementTests', 'deleteInboxPlacementTest',
        'getInboxPlacementWebhook', 'setInboxPlacementWebhook',
    );

    private static $downloads = array('getFile', 'scoringGetFile', 'emailFinderGetFile', 'domainSearchGetFile');

    /** Properties the SDK fills itself, never from a JSON field. */
    private static $sdkProperties = array(
        'ZBGetFileResponse' => array('localFilePath'),
        'ZBListEvaluatorResponse' => array('data'),
    );

    /** @var string */
    private $dir;

    /** @var int how many call variants the last sweep made */
    private $swept = 0;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/zb-fieldtypes-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->dir) ?: array() as $name) {
            if (is_file($this->dir . '/' . $name)) {
                unlink($this->dir . '/' . $name);
            }
        }
        @rmdir($this->dir);
    }

    /** @return ZBResponse[] one of every response model, by short class name */
    private static function models()
    {
        $models = array();
        foreach (glob(__DIR__ . '/../src/ZB*Response.php') as $file) {
            $class = 'ZeroBounce\\SDK\\' . basename($file, '.php');
            if ($class !== ZBResponse::class && $class !== 'ZeroBounce\\SDK\\ZBRawJsonResponse'
                && is_subclass_of($class, ZBResponse::class)) {
                $models[basename($file, '.php')] = new $class();
            }
        }
        return $models;
    }

    private static function call($object, $method, array $args = array())
    {
        $reflection = new \ReflectionMethod($object, $method);
        if (PHP_VERSION_ID < 80100) {
            $reflection->setAccessible(true);
        }
        return $reflection->invokeArgs($object, $args);
    }

    /** @return array the required fields of $model with valid values */
    private static function minimal(ZBResponse $model)
    {
        $data = array();
        $types = self::call($model, 'fieldTypes');
        foreach (self::call($model, 'requiredFields', array(array())) as $name) {
            $data[$name] = in_array('string', $types[$name], true) ? '5' : 5;
        }
        return $data;
    }

    /** @return array every decoded JSON value of a type $kinds does not allow */
    private static function wrongValues(array $kinds)
    {
        $wrong = array();
        foreach (array(array('a' => 1), 'x', true, 5, 5.5, array(1)) as $value) {
            if (is_array($value) && in_array('array', $kinds, true)) {
                continue; // an array's rows are checked by itemShapes, not here
            }
            if (!ZBResponse::jsonTypeOk($value, $kinds)) {
                $wrong[] = $value;
            }
        }
        return $wrong;
    }

    public function testTheWalkFindsTheModels()
    {
        $names = array_keys(self::models());
        foreach (array('ZBGetCreditsResponse', 'ZBValidateResponse', 'ZBBatchValidateResponse', 'ZBFileStatusResponse',
            'ZBSendFileResponse', 'ZBDeleteFileResponse', 'ZBGuessFormatResponse', 'ZBFindEmailResponse',
            'ZBFindEmailFormatResponse', 'ZBActivityResponse', 'ZBApiUsageResponse', 'ZBScoreEmailResponse',
            'ZBListEvaluatorResponse') as $name) {
            $this->assertContains($name, $names);
        }
    }

    public function testEveryPropertyOfEveryModelHasAJsonType()
    {
        $missing = array();
        foreach (self::models() as $name => $model) {
            $typed = isset(self::$sdkProperties[$name]) ? self::$sdkProperties[$name] : array();
            foreach (array_keys(self::call($model, 'fieldTypes')) as $key) {
                $typed[] = $model->getClassKey($key);
            }
            foreach (array_keys(self::call($model, 'objectShapes')) as $key) {
                $typed[] = $model->getClassKey($key);
            }
            foreach ((new \ReflectionClass($model))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                if (!$property->isStatic() && !in_array($property->getName(), $typed, true)) {
                    $missing[] = $name . '::' . $property->getName();
                }
            }
        }
        $this->assertSame(array(), $missing);
    }

    public function testEveryFieldRejectsEveryOtherJsonType()
    {
        $accepted = array();
        foreach (self::models() as $name => $model) {
            foreach (self::call($model, 'fieldTypes') as $field => $kinds) {
                foreach (self::wrongValues($kinds) as $wrong) {
                    try {
                        $model->checkShape(array_merge(self::minimal($model), array($field => $wrong)));
                        $accepted[] = "$name.$field " . json_encode($wrong);
                    } catch (ZBApiException $e) {
                        $this->assertSame(200, $e->getStatusCode());
                        $this->assertStringNotContainsString(json_encode($wrong), $e->getMessage());
                    }
                }
            }
        }
        $this->assertSame(array(), $accepted);
    }

    public function testNullIsFineForEveryOptionalField()
    {
        foreach (self::models() as $name => $model) {
            $required = self::call($model, 'requiredFields', array(array()));
            foreach (array_keys(self::call($model, 'fieldTypes')) as $field) {
                if (!in_array($field, $required, true)) {
                    $model->checkShape(array_merge(self::minimal($model), array($field => null)));
                }
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testArrayRowsAreChecked()
    {
        foreach (self::models() as $name => $model) {
            foreach (self::call($model, 'itemShapes') as $field => $shape) {
                $rowTypes = $shape instanceof ZBResponse ? self::call($shape, 'fieldTypes') : $shape;
                $row = $shape instanceof ZBResponse ? self::minimal($shape) : array();
                $row[array_keys($rowTypes)[0]] = array('a' => 1);
                foreach (array(array(5), array($row)) as $rows) {
                    try {
                        $model->checkShape(array_merge(self::minimal($model), array($field => $rows)));
                        $this->fail("$name.$field accepted " . json_encode($rows));
                    } catch (ZBApiException $e) {
                        $this->assertSame(200, $e->getStatusCode());
                    }
                }
            }
        }
    }

    /**
     * A: null in an optional list field is never an error. A dynamically typed SDK returns it as received, for
     * every field alike, so email_batch and errors read as null (standard.md section 3).
     */
    public function testNullListFieldsAreReturnedAsReceived()
    {
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        $cases = array(
            '{"email_batch":null,"errors":null}' => array(null, null),
            '{"email_batch":[],"errors":null}' => array(array(), null),
            '{"email_batch":null,"errors":[]}' => array(null, array()),
        );
        foreach ($cases as $body => $expected) {
            $client->answer['body'] = $body;
            $result = $client->validateBatch(array('a@example.com'));
            $this->assertSame($expected[0], $result->emailBatch, $body);
            $this->assertSame($expected[1], $result->errors, $body);
        }
    }

    /**
     * D: json_decode(..., true) reads {} and [] alike, so an empty JSON object where the documentation says an
     * array (or a non-empty object keyed 0, 1, ...) must be told apart from the array by the raw body.
     */
    public function testAnObjectWhereAnArrayIsDocumentedIsAnErrorWithStatus200()
    {
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        $batch = function () use ($client) { $client->validateBatch(array('a@example.com')); };
        foreach (array('{"email_batch":{},"errors":[]}', '{"email_batch":[],"errors":{}}',
            '{"email_batch":{"0":{"address":"a@b.c","status":"valid"}},"errors":[]}',
            '{"email_batch":[],"errors":{"0":["x","a@b.c"]}}') as $body) {
            $client->answer['body'] = $body;
            $this->errorFor($batch, $body);
        }
        $guess = function () use ($client) {
            $this->quietly(function () use ($client) { $client->guessFormat('example.com', null, null, null); });
        };
        foreach (array('{"domain":"x.com","format":"f","other_domain_formats":{}}',
            '{"domain":"x.com","format":"f","other_domain_formats":{"0":{"format":"first","confidence":"low"}}}') as $body) {
            $client->answer['body'] = $body;
            $this->errorFor($guess, $body);
        }
        $status = function () use ($client) { $client->fileStatus('f1'); };
        foreach (array('{"success":true,"message":{},"file_status":"Processing"}',
            '{"success":true,"message":{"0":"x"},"file_status":"Processing"}') as $body) {
            $client->answer['body'] = $body;
            $this->errorFor($status, $body);
        }
        // A row list checked only by its item shape (no field type) gets the same check.
        $rows = new class extends ZBResponse {
            protected function itemShapes()
            {
                return array('rows' => array('a' => array('string')));
            }
        };
        foreach (array('{"rows":{}}', '{"rows":{"0":{"a":"x"}}}') as $body) {
            $this->errorFor(function () use ($rows, $body) { $rows->Deserialize($body); }, $body);
        }
        $rows->Deserialize('{"rows":[{"a":"x"}]}');
        $this->addToAssertionCount(1);
        // The same fields as arrays are still results.
        $client->answer['body'] = '{"email_batch":[],"errors":[]}';
        $this->assertSame(array(), $client->validateBatch(array('a@example.com'))->errors);
        $client->answer['body'] = '{"domain":"x.com","format":"f","other_domain_formats":[]}';
        $guess();
        $this->addToAssertionCount(1);
    }

    /**
     * B: a file-job message may arrive as a list of strings. The public type is one string on the file status
     * answer, so the list is joined with newlines there; the send and delete answers document an array, so the
     * list is kept (standard.md section 3).
     */
    public function testAFileJobMessageListMatchesItsPublicType()
    {
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        $client->answer['body'] = '{"success":true,"message":["Processing","Queued"],"file_id":"f1","file_status":"Processing"}';
        $this->assertSame("Processing\nQueued", $client->fileStatus('f1')->message);
        $client->answer['body'] = '{"success":true,"message":["Processing"],"file_id":"f1","file_status":"Processing"}';
        $this->assertSame('Processing', $client->fileStatus('f1')->message);
        $client->answer['body'] = '{"success":true,"message":"Processing","file_id":"f1","file_status":"Processing"}';
        $this->assertSame('Processing', $client->fileStatus('f1')->message);
        $client->answer['body'] = '{"success":true,"message":["File Deleted","Gone"],"file_id":"f1"}';
        $this->assertSame(array('File Deleted', 'Gone'), $client->deleteFile('f1')->message);
        $client->answer['body'] = '{"success":true,"message":"File Deleted","file_id":"f1"}';
        $this->assertSame(array('File Deleted'), $client->deleteFile('f1')->message);
        $client->answer['body'] = '{"success":true,"message":["File Accepted","Queued"],"file_name":"f.csv","file_id":"f1"}';
        $sent = $client->sendFile(__DIR__ . '/email_file.csv', 1);
        $this->assertSame(array('File Accepted', 'Queued'), $sent->message);
        $this->assertStringContainsString('ZBFileStatusResponse', (string)$client->fileStatus('f1'));
    }

    public function testNullOptionalFieldsOfEveryTypedAnswerAreNotErrors()
    {
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        $calls = array(
            'findEmailFormat' => function () use ($client) { return $client->findEmailFormat('example.com', 'Example'); },
            'findEmail' => function () use ($client) { return $client->findEmail('example.com', 'Ann', 'Example'); },
            'fileStatus' => function () use ($client) { return $client->fileStatus('f1'); },
        );
        $fields = array(
            'findEmailFormat' => array('email', 'email_confidence', 'domain', 'company_name'),
            'findEmail' => array('email', 'domain', 'company_name', 'failure_reason'),
            'fileStatus' => array('file_id', 'upload_date', 'file_status', 'message', 'return_url'),
        );
        foreach ($calls as $name => $call) {
            foreach ($fields[$name] as $field) {
                $client->answer['body'] = '{"success":true,"' . $field . '":null}';
                $result = $call();
                $this->assertInstanceOf(ZBResponse::class, $result, "$name $field");
            }
        }
    }

    /** @return string[] what each typed call does with $body, unless it is an error with status 200 */
    private function sweep($body)
    {
        $client = new CannedFileClient(200, 'application/json', $body);
        $client->initialize('fieldtypes-key');
        $wrong = array();
        $this->swept = 0;
        foreach ($this->sweepCalls($client, $this->dir . '/result.csv') as $name => $variants) {
            if (in_array($name, self::$downloads, true) || in_array($name, self::$rawCalls, true)
                || strpos($name, 'download') === 0) {
                continue;
            }
            foreach ($variants as $i => $call) {
                $this->swept++;
                try {
                    $this->quietly($call);
                    $wrong[] = "$name#$i accepted";
                } catch (ZBApiException $e) {
                    if ($e->getStatusCode() !== 200) {
                        $wrong[] = "$name#$i status " . $e->getStatusCode();
                    }
                } catch (\Throwable $e) {
                    $wrong[] = "$name#$i " . get_class($e);
                }
            }
        }
        return $wrong;
    }

    public function testEveryTypedCallChecksItsFields()
    {
        $fields = array();
        foreach (self::models() as $model) {
            $fields += self::call($model, 'fieldTypes');
        }
        // The error and success keys have their own checks (E2, E4); here only field types count.
        foreach (array('error', 'Error', 'error_message', 'message', 'Message', 'success') as $key) {
            unset($fields[$key]);
        }
        $good = array_fill_keys(array_keys($fields), null);
        $good['Credits'] = '5';
        $good['address'] = 'a@example.com';
        $good['status'] = 'valid';
        $this->assertSame(array(), array_filter($this->sweep(json_encode($good)), function ($line) {
            return strpos($line, 'accepted') === false;
        }), 'the valid body is accepted');
        $bad = array_fill_keys(array_keys($fields), array('a' => 1));
        $this->assertSame(array(), $this->sweep(json_encode($bad)));
        $this->assertGreaterThan(40, $this->swept);
        $names = array_keys($this->sweepCalls(new CannedFileClient(200, 'application/json', '{}'), $this->dir . '/r.csv'));
        foreach (self::$rawCalls as $raw) {
            $this->assertContains($raw, $names);
        }
    }

    private function errorFor(callable $call, $body)
    {
        try {
            $call();
        } catch (ZBApiException $e) {
            $this->assertSame(200, $e->getStatusCode(), $body);
            // {} carries no result: the message-only rule, not a shape error.
            $this->assertStringContainsString($body === '{}' ? 'Request failed' : 'unexpected shape', $e->getMessage(), $body);
            return;
        }
        $this->fail('accepted ' . $body);
    }

    public function testCreditsMustBeAnIntegerAsAJsonStringOrNumber()
    {
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        foreach (array(false, true) as $post) {
            $call = function () use ($client, $post) { return $client->getCredits($post); };
            foreach (array('{}', '{"Credits":null}', '{"Credits":true}', '{"Credits":false}', '{"Credits":5.5}',
                '{"Credits":5.0}', '{"Credits":1e3}', '{"Credits":99999999999999999999}',
                '{"Credits":"abc"}', '{"Credits":"5.0"}', '{"Credits":""}', '{"Credits":" 5"}', '{"Credits":"5\n"}',
                '{"Credits":[1]}', '{"Credits":{"a":1}}') as $body) {
                $client->answer['body'] = $body;
                $this->errorFor($call, $body);
            }
            // The live API sends a JSON string; zerobounce.net's example a JSON number. Both are kept as sent.
            $client->answer['body'] = '{"Credits":"-1"}';
            $this->assertSame('-1', $call()->credits);
            $client->answer['body'] = '{"Credits":"12345"}';
            $this->assertSame('12345', $call()->credits);
            $client->answer['body'] = '{"Credits":2375323}';
            $this->assertSame(2375323, $call()->credits);
            $client->answer['body'] = '{"Credits":-1}';
            $this->assertSame(-1, $call()->credits);
            $client->answer['body'] = '{"Credits":0}';
            $this->assertSame(0, $call()->credits);
        }
    }

    public function testValidateNeedsAStringAddressAndStatus()
    {
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        $post = new ZBValidateOptions();
        $post->usePost = true;
        foreach (array(null, $post) as $options) {
            $call = function () use ($client, $options) { return $client->validate('a@example.com', null, $options); };
            foreach (array('{"address":true,"status":"valid"}', '{"address":"a@b.c","status":5}', '{"address":"a@b.c"}',
                '{"status":"valid"}', '{"address":null,"status":"valid"}', '{}',
                '{"address":"a@b.c","status":"valid","free_email":5}',
                '{"address":"a@b.c","status":"valid","domain_age_days":9692}') as $body) {
                $client->answer['body'] = $body;
                $this->errorFor($call, $body);
            }
            $client->answer['body'] = '{"address":"a@b.c","status":"brand_new"}';
            $this->assertSame('brand_new', $call()->status);
        }
    }

    public function testBatchRowsAreChecked()
    {
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        $call = function () use ($client) { return $client->validateBatch(array('a@example.com')); };
        foreach (array('{"email_batch":[{"address":"a@b.c","status":5}],"errors":[]}',
            '{"email_batch":[{"status":"valid"}],"errors":[]}',
            '{"email_batch":[{"address":"a@b.c"}],"errors":[]}',
            '{"email_batch":[{"address":null,"status":"valid"}],"errors":[]}',
            '{"email_batch":[{"address":"a@b.c","status":null}],"errors":[]}',
            '{"email_batch":[5],"errors":[]}',
            '{"email_batch":[null],"errors":[]}',
            '{"email_batch":["a@b.c"],"errors":[]}',
            '{"email_batch":[["a@b.c","valid"]],"errors":[]}',
            '{"email_batch":[],"errors":[5]}',
            '{"email_batch":[],"errors":[null]}',
            '{"email_batch":[],"errors":[["x","a@b.c"]]}',
            '{"email_batch":[],"errors":[{"error":5,"email_address":"a@b.c"}]}') as $body) {
            $client->answer['body'] = $body;
            $this->errorFor($call, $body);
        }
    }

    /** Documented example responses (zerobounce.net/docs) and the live-recorded shapes. */
    private static $documented = array(
        'getCredits' => '{"Credits":"2375323"}',
        'validate' => '{"address":"flowerjill@aol.com","status":"valid","sub_status":"","free_email":true,"did_you_mean":null,"account":"flowerjill","domain":"aol.com","domain_age_days":"9692","active_in_days":"180","smtp_provider":"yahoo","mx_found":"true","mx_record":"mx-aol.mail.gm0.yahoodns.net","firstname":"Jill","lastname":"Stein","gender":"female","country":"United States","region":"Florida","city":"West Palm Beach","zipcode":"33401","processed_at":"2017-04-01 02:48:02.592"}',
        'validateGreylist' => '{"Message":"Greylist validation still in progress..."}',
        'validateBatch' => '{"email_batch":[{"address":"valid@example.com","status":"valid","sub_status":"","free_email":false,"did_you_mean":null,"account":null,"domain":null,"domain_age_days":"9692","active_in_days":"180","smtp_provider":"example","mx_found":"true","mx_record":"mx.example.com","firstname":"zero","lastname":"bounce","gender":"male","country":null,"region":null,"city":null,"zipcode":null,"processed_at":"2020-09-17 17:43:11.829"}],"errors":[]}',
        'getApiUsage' => '{"total":3,"status_valid":1,"status_invalid":2,"status_catch_all":0,"status_do_not_mail":0,"status_spamtrap":0,"status_unknown":0,"sub_status_toxic":0,"sub_status_disposable":0,"sub_status_role_based":0,"sub_status_possible_trap":0,"sub_status_global_suppression":0,"sub_status_timeout_exceeded":0,"sub_status_mail_server_temporary_error":0,"sub_status_mail_server_did_not_respond":0,"sub_status_greylisted":0,"sub_status_antispam_system":0,"sub_status_does_not_accept_mail":0,"sub_status_exception_occurred":0,"sub_status_failed_syntax_check":0,"sub_status_mailbox_not_found":2,"sub_status_unroutable_ip_address":0,"sub_status_possible_typo":0,"sub_status_no_dns_entries":0,"sub_status_role_based_catch_all":0,"sub_status_mailbox_quota_exceeded":0,"sub_status_forcible_disconnect":0,"sub_status_failed_smtp_connection":0,"sub_status_mx_forward":0,"sub_status_alternate":0,"sub_status_blocked":0,"sub_status_allowed":0,"start_date":"4/1/2018","end_date":"9/9/2019"}',
        'getActivity' => '{"found":true,"active_in_days":"180"}',
        'scoreEmail' => '{"email":"valid@example.com","score":10}',
        'sendFile' => '{"success":true,"message":"File Accepted","file_name":"Your file name.csv","file_id":"aaaaaaaa-zzzz-xxxx-yyyy-5003727fffff"}',
        'fileStatus' => '{"success":true,"file_id":"84946fc8-3f89-428a-9d0d-382fbe18cb24","file_name":"validation.csv","upload_date":"2025-10-16T08:28:37Z","file_status":"Processing","complete_percentage":"0%","error_reason":null,"return_url":null}',
        'deleteFile' => '{"success":true,"message":"File Deleted","file_name":"test2","file_id":"b222a0fd-90d5-416c-8f1a-9cc3851fc823"}',
        'guessFormat' => '{"email":"john.doe@example.com","domain":"example.com","format":"first.last","status":"valid","sub_status":"","confidence":"high","did_you_mean":"","failure_reason":"","other_domain_formats":[{"format":"first_last","confidence":"high"},{"format":"first","confidence":"medium"}]}',
        'findEmail' => '{"email":"john.doe@example.com","email_confidence":"HIGH","domain":"example.com","company_name":"Example","did_you_mean":"","failure_reason":""}',
        'findEmailFormat' => '{"domain":"example.com","company_name":"Example","format":"first.last","confidence":"high","did_you_mean":"","failure_reason":"","other_domain_formats":[{"format":"first","confidence":"low"}]}',
        'getListEvaluatorResult' => '{"file_id":"ev-1","status":"finished","progress":100,"invalid_percentage":4.2,"catch_all_percentage":0,"activity_data_percentage":0,"abuse":true,"do_not_mail":false,"spam_trap":false,"total_risky_percentage":0,"error_message":""}',
    );

    public function testEveryDocumentedExampleParses()
    {
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        $calls = $this->sweepCalls($client, $this->dir . '/result.csv');
        foreach (self::$documented as $example => $body) {
            $name = $example === 'validateGreylist' ? 'validate' : $example;
            $this->assertArrayHasKey($name, $calls, $example);
            $client->answer['body'] = $body;
            foreach ($calls[$name] as $call) {
                $this->quietly($call);
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testEveryCallReportsADeadKeyWithStatus200()
    {
        $uploads = array('sendFile', 'scoringSendFile', 'sendFileStream', 'scoringSendFileStream', 'sendEmailFinderFile',
            'sendEmailFinderFileStream', 'sendDomainSearchFile', 'sendDomainSearchFileStream', 'sendListEvaluatorFile',
            'sendListEvaluatorFileStream');
        $names = array_keys($this->sweepCalls(new CannedFileClient(200, 'application/json', '{}'), $this->dir . '/r.csv'));
        foreach ($uploads as $upload) {
            $this->assertContains($upload, $names);
        }
        foreach (array('{"error":"Invalid API key or your account ran out of credits"}', '{"error_message":"Invalid API key"}',
            '{"Error":"Invalid API key or your account ran out of credits"}') as $body) {
            $client = new CannedFileClient(200, 'application/json', $body);
            $client->initialize('fieldtypes-key');
            $wrong = array();
            foreach ($this->sweepCalls($client, $this->dir . '/result.csv') as $name => $variants) {
                foreach ($variants as $i => $call) {
                    try {
                        $this->quietly($call);
                        $wrong[] = "$name#$i accepted";
                    } catch (ZBApiException $e) {
                        if ($e->getStatusCode() !== 200 || strpos($e->getMessage(), 'Invalid API key') === false) {
                            $wrong[] = "$name#$i " . $e->getStatusCode() . ' ' . $e->getMessage();
                        }
                    }
                }
            }
            $this->assertSame(array(), $wrong, $body);
        }
    }

    // -- Example responses copied verbatim from zerobounce.net/docs (the page each one is on is named above it).
    // Success examples must parse; the documented error examples must be API errors with status 200.

    private static function siteResults()
    {
        return array(
            // _ai-scoring-api_ai-scoring-api__file-status_api-file-status-response.html
            array('scoringFileStatus', <<<'JSON'
{
          "success": true,
          "file_id": "aaaaaaaa-zzzz-xxxx-yyyy-5003727fffff",
          "file_name": "Your file name.csv",
          "upload_date": "2023-04-28T15:25:41Z",
          "file_status": "Complete",
          "complete_percentage": "100%",
          "return_url": "Your return URL if provided when calling sendfile API"
      }
JSON
            ),
            // _ai-scoring-api_ai-scoring-api__send-file_api-send-file-response.html
            array('scoringSendFile', <<<'JSON'
{
          "success": true,
          "message": "File Accepted",
          "file_name": "Your file name.csv",
          "file_id": "aaaaaaaa-zzzz-xxxx-yyyy-5003727fffff"
      }
JSON
            ),
            // _ai-scoring-api_ai_scoring_delete_file_scoring__delete-file.html
            array('scoringDeleteFile', <<<'JSON'
{
        "success": true,
        "message": "File Deleted",
        "file_name": "test2",
        "file_id": "b222a0fd-90d5-416c-8f1a-9cc3851fc823"
    }
JSON
            ),
            // _email-validation-api-quickstart_v2-credit-balance_response.html
            array('getCredits', <<<'JSON'
{"Credits":2375323}
JSON
            ),
            // _email-validation-api-quickstart_v2-delete-file_response.html
            array('deleteFile', <<<'JSON'
{
    "success": true,
    "message": "File Deleted",
    "file_name": "test2",
    "file_id": "b222a0fd-90d5-416c-8f1a-9cc3851fc823"
  }
JSON
            ),
            // _email-validation-api-quickstart_v2-file-status_response.html
            array('fileStatus', <<<'JSON'
{
    "success": true,
    "file_id": "aaaaaaaa-zzzz-xxxx-yyyy-5003727fffff",
    "file_name": "Your file name.csv",
    "upload_date": "2023-04-28T15:25:41Z",
    "file_status": "Complete",
    "file_phase_2_status": "N/A",
    "complete_percentage": "100%",
    "return_url": "Your return URL if provided when calling sendfile API"
  }
JSON
            ),
            // _email-validation-api-quickstart_v2-file-status_response.html
            array('fileStatus', <<<'JSON'
{
    "success": true,
    "file_id": "aaaaaaaa-zzzz-xxxx-yyyy-5003727fffff",
    "file_name": "Your file name.csv",
    "upload_date": "2023-04-28T15:25:41Z",
    "file_status": "Complete",
    "file_phase_2_status": "Complete",
    "complete_percentage": "100%",
    "return_url": "Your return URL if provided when calling sendfile API"
  }
JSON
            ),
            // _email-validation-api-quickstart_v2-send-file_response.html
            array('sendFile', <<<'JSON'
{
      "success": true,
      "message": "File Accepted",
      "file_name": "Your file name.csv",
      "file_id": "aaaaaaaa-zzzz-xxxx-yyyy-5003727fffff"
    }
JSON
            ),
            // _email-validation-api-quickstart_v2-validate-emails_response.html
            array('validate', <<<'JSON'
{
      "address": "john.doe@zerobounce.net",
      "status": "valid",
      "sub_status": "",
      "free_email": false,
      "catchall_domain": true,
      "did_you_mean": null,
      "account": "johndoe",
      "domain": "zerobounce.net",
      "domain_age_days": "3431",
      "active_in_days": "30",
      "active_first_seen": "2026-02-25",
      "smtp_provider": "g-suite",
      "mx_found": "true",
      "mx_record": "aspmx.l.google.com",
      "firstname": "dan",
      "lastname": "cotet",
      "gender": "male",
      "country": null,
      "region": null,
      "city": null,
      "zipcode": null,
      "processed_at": "2026-06-18 07:05:00.033"
  }
JSON
            ),
            // _email-validation-api-quickstart_v2-batch-validate-emails_response.html
            array('validateBatch', <<<'JSON'
{
      "email_batch": [
          {
              "address": "john.doe@zerobounce.net",
              "status": "valid",
              "sub_status": "",
              "free_email": false,
              "catchall_domain": true,
              "did_you_mean": null,
              "account": "johndoe",
              "domain": "zerobounce.net",
              "domain_age_days": "3431",
              "active_in_days": "30",
              "active_first_seen": "2026-02-25",
              "smtp_provider": "g-suite",
              "mx_found": "true",
              "mx_record": "aspmx.l.google.com",
              "firstname": "dan",
              "lastname": "cotet",
              "gender": "male",
              "country": null,
              "region": null,
              "city": null,
              "zipcode": null,
              "processed_at": "2026-06-18 07:05:00.033"
          },
          {
              "address": "invalid@example.com",
              "status": "invalid",
              "sub_status": "mailbox_not_found",
              "free_email": false,
              "did_you_mean": null,
              "account": null,
              "domain": null,
              "domain_age_days": "9692",
              "active_in_days": "365",
              "active_first_seen": "2026-02-25",
              "smtp_provider": "example",
              "mx_found": "true",
              "mx_record": "mx.example.com",
              "catchall_domain": false,
              "firstname": "zero",
              "lastname": "bounce",
              "gender": "male",
              "country": null,
              "region": null,
              "city": null,
              "zipcode": null,
              "processed_at": "2020-09-17 17:43:11.830"
          },
          {
              "address": "disposable@example.com",
              "status": "do_not_mail",
              "sub_status": "disposable",
              "free_email": false,
              "did_you_mean": null,
              "account": null,
              "domain": null,
              "domain_age_days": "9692",
              "active_in_days": "365",
              "active_first_seen": "2026-02-25",
              "smtp_provider": "example",
              "mx_found": "true",
              "mx_record": "mx.example.com",
              "catchall_domain": false,
              "firstname": "zero",
              "lastname": "bounce",
              "gender": "male",
              "country": null,
              "region": null,
              "city": null,
              "zipcode": null,
              "processed_at": "2020-09-17 17:43:11.830"
          }
      ],
      "errors": []
  }
JSON
            ),
            // _email-validation-api-quickstart_v2-get-api-usage_response.html
            array('getApiUsage', <<<'JSON'
{
      "total": 120,
      "status_valid": 17,
      "status_invalid": 69,
      "status_catch_all": 9,
      "status_do_not_mail": 16,
      "status_spamtrap": 0,
      "status_unknown": 6,
      "sub_status_toxic": 0,
      "sub_status_disposable": 1,
      "sub_status_role_based": 1,
      "sub_status_possible_trap": 0,
      "sub_status_global_suppression": 14,
      "sub_status_timeout_exceeded": 0,
      "sub_status_mail_server_temporary_error": 0,
      "sub_status_mail_server_did_not_respond": 0,
      "sub_status_greylisted": 6,
      "sub_status_antispam_system": 0,
      "sub_status_does_not_accept_mail": 27,
      "sub_status_exception_occurred": 0,
      "sub_status_failed_syntax_check": 20,
      "sub_status_mailbox_not_found": 12,
      "sub_status_unroutable_ip_address": 0,
      "sub_status_possible_typo": 0,
      "sub_status_no_dns_entries": 10,
      "sub_status_role_based_catch_all": 0,
      "sub_status_mailbox_quota_exceeded": 0,
      "sub_status_forcible_disconnect": 0,
      "sub_status_failed_smtp_connection": 0,
      "sub_status_leading_period_removed": 0,
      "sub_status_alias_address": 2,
      "sub_status_mx_forward": 0,
      "sub_status_alternate": 0,
      "sub_status_blocked": 0,
      "sub_status_allowed": 0,
      "start_date": "1/1/2023",
      "end_date": "1/30/2024"
    }
JSON
            ),
        );
    }

    private static function siteErrors()
    {
        return array(
            // _ai-scoring-api_ai-scoring-api__file-status_api-file-status-response.html
            array('scoringFileStatus', <<<'JSON'
{
          "success": false,
          "message": "Error messages"
      }
JSON
            ),
            // _ai-scoring-api_ai-scoring-api__send-file_api-send-file-response.html
            array('scoringSendFile', <<<'JSON'
{
          "success": false,
          "message": [
              "Error messages"
          ]
      }
JSON
            ),
            // _ai-scoring-api_ai_scoring_delete_file_scoring__delete-file.html
            array('scoringDeleteFile', <<<'JSON'
{
        "success": false,
        "message": "File cannot be found."
    }
JSON
            ),
            // _email-validation-api-quickstart_v2-batch-validate-emails_response.html
            array('validateBatch', <<<'JSON'
{
      "email_batch": [],
      "errors": [
          {
              "error": "Invalid API Key or your account ran out of credits",
              "email_address": "all"
          }
      ]
    }
JSON
            ),
            // _email-validation-api-quickstart_v2-delete-file_response.html
            array('deleteFile', <<<'JSON'
{
    "success": false,
    "error_message": "File cannot be found."
  }
JSON
            ),
            // _email-validation-api-quickstart_v2-file-status_response.html
            array('fileStatus', <<<'JSON'
{      
    "success": false,
    "error_message": "Error messages"
  }
JSON
            ),
            // _email-validation-api-quickstart_v2-get-api-usage_response.html
            array('getApiUsage', <<<'JSON'
{"error":"Invalid API Key"}
JSON
            ),
            // _email-validation-api-quickstart_v2-get-api-usage_response.html
            array('getApiUsage', <<<'JSON'
{"error":"Invalid Date"}
JSON
            ),
            // _email-validation-api-quickstart_v2-send-file_response.html
            array('sendFile', <<<'JSON'
{
      "success": false,
      "error_message": "Error messages"
    }
JSON
            ),
            // _email-validation-api-quickstart_v2-validate-emails_response.html
            array('validate', <<<'JSON'
{"error":"Invalid API Key or your account ran out of credits"}
JSON
            ),
        );
    }

    public function testEveryZeroBounceNetResultParses()
    {
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        $calls = $this->sweepCalls($client, $this->dir . '/result.csv');
        foreach (self::siteResults() as $example) {
            list($name, $body) = $example;
            $this->assertArrayHasKey($name, $calls);
            $client->answer['body'] = $body;
            foreach ($calls[$name] as $call) {
                $this->quietly($call);
            }
        }
        $client->answer['body'] = '{"Credits":2375323}';
        $this->assertSame(2375323, $client->getCredits()->credits);
    }

    public function testEveryZeroBounceNetErrorIsAnErrorWithStatus200()
    {
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        $calls = $this->sweepCalls($client, $this->dir . '/result.csv');
        foreach (self::siteErrors() as $example) {
            list($name, $body) = $example;
            $this->assertArrayHasKey($name, $calls);
            $client->answer['body'] = $body;
            foreach ($calls[$name] as $i => $call) {
                try {
                    $this->quietly($call);
                    $this->fail("$name#$i accepted $body");
                } catch (ZBApiException $e) {
                    $this->assertSame(200, $e->getStatusCode(), $body);
                }
            }
        }
    }

    // -- Nested paths: every wrong JSON type at every array item, row and row field --------------

    /** Documented answers with nested values, by call: [body, model]. */
    private static function nestedExamples()
    {
        return array(
            'validateBatch' => array(self::$documented['validateBatch'], 'ZBBatchValidateResponse'),
            'validateBatch ' => array('{"email_batch":[],"errors":[{"error":"Invalid email","email_address":"a@b.c"}]}', 'ZBBatchValidateResponse'),
            'guessFormat' => array(self::$documented['guessFormat'], 'ZBGuessFormatResponse'),
            'findEmailFormat' => array(self::$documented['findEmailFormat'], 'ZBFindEmailFormatResponse'),
            'sendFile' => array('{"success":true,"message":["File Accepted"],"file_name":"f.csv","file_id":"f1"}', 'ZBSendFileResponse'),
            'fileStatus' => array('{"success":true,"message":["Processing"],"file_id":"f1"}', 'ZBFileStatusResponse'),
            'deleteFile' => array('{"success":true,"message":["File Deleted"],"file_id":"f1"}', 'ZBDeleteFileResponse'),
        );
    }

    /**
     * @return array[] [path, decoded body] for every wrong JSON type at every nested path of $data: an object in
     *   place of an array of rows, each row that is not an object, each row field of a type its shape does not
     *   allow (or null where required), and each item of a string array that is not a string
     */
    private static function nestedMutations(ZBResponse $model, array $data)
    {
        $out = array();
        $shapes = self::call($model, 'itemShapes');
        foreach (self::call($model, 'fieldTypes') as $name => $kinds) {
            if (!isset($data[$name]) || !is_array($data[$name]) || count($data[$name]) === 0) {
                continue;
            }
            $items = $data[$name];
            if (!isset($shapes[$name])) {
                foreach ($items as $index => $item) {
                    foreach (array(5, 5.5, true, null, array('a' => 1), array(1)) as $wrong) {
                        $copy = $items;
                        $copy[$index] = $wrong;
                        $out[] = array("{$name}[{$index}]", array_merge($data, array($name => $copy)));
                    }
                }
                continue;
            }
            $shape = $shapes[$name];
            $out[] = array($name . ' as an object', array_merge($data, array($name => array('a' => $items[0]))));
            $rowTypes = $shape instanceof ZBResponse ? self::call($shape, 'fieldTypes') : $shape;
            foreach ($items as $index => $item) {
                foreach (array(5, 5.5, true, null, 'x', array(1), array('x', 'y')) as $wrong) {
                    $copy = $items;
                    $copy[$index] = $wrong;
                    $out[] = array("{$name}[{$index}]", array_merge($data, array($name => $copy)));
                }
                $required = $shape instanceof ZBResponse ? self::call($shape, 'requiredFields', array($item)) : array();
                foreach ($rowTypes as $field => $fieldKinds) {
                    $wrongs = self::wrongValues($fieldKinds);
                    if (in_array($field, $required, true)) {
                        $wrongs[] = null;
                    }
                    foreach ($wrongs as $wrong) {
                        $copy = $items;
                        $copy[$index] = array_merge($item, array($field => $wrong));
                        $out[] = array("{$name}[{$index}].{$field}", array_merge($data, array($name => $copy)));
                    }
                }
            }
        }
        return $out;
    }

    public function testEveryNestedPathRejectsEveryWrongType()
    {
        $models = self::models();
        $client = new CannedFileClient(200, 'application/json', '');
        $client->initialize('fieldtypes-key');
        $calls = $this->sweepCalls($client, $this->dir . '/result.csv');
        $wrong = array();
        $count = 0;
        foreach (self::nestedExamples() as $name => $example) {
            list($body, $model) = $example;
            $name = trim($name);
            foreach ($calls[$name] as $i => $call) {
                $client->answer['body'] = $body;
                $this->quietly($call);
                foreach (self::nestedMutations($models[$model], json_decode($body, true)) as $mutation) {
                    list($path, $data) = $mutation;
                    $count++;
                    $client->answer['body'] = json_encode($data);
                    try {
                        $this->quietly($call);
                        $wrong[] = "$name#$i $path accepted " . $client->answer['body'];
                    } catch (ZBApiException $e) {
                        if ($e->getStatusCode() !== 200) {
                            $wrong[] = "$name#$i $path status " . $e->getStatusCode();
                        }
                    } catch (\Throwable $e) {
                        $wrong[] = "$name#$i $path " . get_class($e);
                    }
                }
            }
        }
        $this->assertGreaterThan(200, $count);
        $this->assertSame(array(), $wrong);
    }
}
