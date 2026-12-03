<?php

namespace ZeroBounce\Tests;

use PHPUnit\Framework\TestCase;
use ZeroBounce\SDK\ZBApiException;
use ZeroBounce\SDK\ZBBatchValidateResponse;
use ZeroBounce\SDK\ZBDetectedService;
use ZeroBounce\SDK\ZBDomainDetectedServices;
use ZeroBounce\SDK\ZBValidateResponse;

/**
 * domain_detected_services on the validate result (awaitDomainInfo): parsing, null and absent,
 * wrong types at every nested path, and the places that walk the fields.
 */
class DomainDetectedServicesTest extends TestCase
{
    private static function body(array $extra = array(), $drop = false)
    {
        $data = json_decode(file_get_contents(__DIR__ . '/fixtures/validate-await.json'), true);
        if ($drop) {
            unset($data['domain_detected_services']);
        }
        return array_merge($data, $extra);
    }

    private static function parse(array $data)
    {
        $response = new ZBValidateResponse();
        $response->Deserialize(json_encode($data));
        return $response;
    }

    public function testParsesTheFullObject()
    {
        $r = self::parse(self::body());
        $this->assertInstanceOf(ZBDomainDetectedServices::class, $r->domainDetectedServices);
        $this->assertCount(2, $r->domainDetectedServices->integrations);
        $this->assertInstanceOf(ZBDetectedService::class, $r->domainDetectedServices->integrations[0]);
        $this->assertSame('Shopify', $r->domainDetectedServices->integrations[0]->name);
        $this->assertSame('shopify', $r->domainDetectedServices->integrations[0]->key);
        $this->assertSame('Sales & Marketing', $r->domainDetectedServices->integrations[0]->category);
        $this->assertSame('microsoft_365', $r->domainDetectedServices->services[0]->key);
        $this->assertSame('not_found', $r->domainRegistrantCompanyName);
        $array = $r->toArray();
        $this->assertSame('stripe', $array['domainDetectedServices']['integrations'][1]['key']);
        $text = (string)$r;
        $this->assertStringContainsString('domainDetectedServices=ZBDomainDetectedServices{integrations=[ZBDetectedService{name=\'Shopify\'', $text);
    }

    public function testParsesEmptyListsNullAndAbsent()
    {
        $r = self::parse(self::body(array('domain_detected_services' => array('integrations' => array(), 'services' => array()))));
        $this->assertSame(array(), $r->domainDetectedServices->integrations);
        $this->assertSame(array(), $r->domainDetectedServices->services);

        $r = self::parse(self::body(array('domain_detected_services' => null)));
        $this->assertNull($r->domainDetectedServices);
        $this->assertStringContainsString('domainDetectedServices=NULL', (string)$r);

        $r = self::parse(self::body(array(), true));
        $this->assertNull($r->domainDetectedServices);
        $r = self::parse(self::body(array('domain_detected_services' => array('integrations' => null))));
        $this->assertNull($r->domainDetectedServices->integrations);
        $this->assertNull($r->domainDetectedServices->services);
    }

    public function testBatchRowsCarryIt()
    {
        $batch = new ZBBatchValidateResponse();
        $batch->Deserialize(json_encode(array('email_batch' => array(self::body()), 'errors' => array())));
        $this->assertSame('shopify', $batch->emailBatch[0]->domainDetectedServices->integrations[0]->key);
    }

    public function testEveryNestedPathRejectsAWrongType()
    {
        $good = self::body();
        $entry = $good['domain_detected_services']['integrations'][0];
        $cases = array();
        foreach (array('x', 5, 5.5, true, array(1), array('a', 'b')) as $wrong) {
            $cases['object=' . json_encode($wrong)] = array('domain_detected_services' => $wrong);
            foreach (array('integrations', 'services') as $list) {
                $d = $good['domain_detected_services'];
                $d[$list] = $wrong;
                if ($wrong === array(1) || $wrong === array('a', 'b')) {
                    // a list of non-objects
                    $cases["$list=" . json_encode($wrong)] = array('domain_detected_services' => $d);
                    continue;
                }
                $cases["$list=" . json_encode($wrong)] = array('domain_detected_services' => $d);
                $d = $good['domain_detected_services'];
                $d[$list] = array($wrong);
                $cases["$list[0]=" . json_encode($wrong)] = array('domain_detected_services' => $d);
            }
            foreach (array('name', 'key', 'category') as $field) {
                if (is_string($wrong)) {
                    continue;
                }
                $d = $good['domain_detected_services'];
                $d['integrations'][0] = array_merge($entry, array($field => $wrong));
                $cases["integrations[0].$field=" . json_encode($wrong)] = array('domain_detected_services' => $d);
            }
        }
        // {} and [] where an object or a list is documented
        foreach (array('{"integrations":{},"services":[]}', '{"integrations":[],"services":{"0":{"name":"a"}}}',
            '[]') as $json) {
            $raw = '{"address":"a@example.com","status":"valid","domain_detected_services":' . $json . '}';
            try {
                (new ZBValidateResponse())->Deserialize($raw);
                $this->fail("accepted $json");
            } catch (ZBApiException $e) {
                $this->assertSame(200, $e->getStatusCode());
            }
        }
        $this->assertGreaterThan(20, count($cases));
        foreach ($cases as $label => $extra) {
            try {
                self::parse(self::body($extra));
                $this->fail("accepted $label");
            } catch (ZBApiException $e) {
                $this->assertSame(200, $e->getStatusCode(), $label);
                $this->assertStringContainsString('domain_detected_services', $e->getMessage(), $label);
            }
        }
    }
}
