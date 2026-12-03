<?php

namespace ZeroBounce\SDK;

/**
 * The services and integrations detected for a domain, returned as
 * domain_detected_services when validate is called with awaitDomainInfo.
 */
class ZBDomainDetectedServices extends ZBResponse
{
    /** @var ZBDetectedService[]|null */
    public $integrations;

    /** @var ZBDetectedService[]|null */
    public $services;

    protected function fieldTypes()
    {
        return array(
            'integrations' => array('array'),
            'services' => array('array'),
        );
    }

    protected function itemShapes()
    {
        return array(
            'integrations' => new ZBDetectedService(),
            'services' => new ZBDetectedService(),
        );
    }

    public function getValue($classKey, $value)
    {
        if (($classKey === 'integrations' || $classKey === 'services') && is_array($value)) {
            $list = array();
            foreach ($value as $item) {
                $service = new ZBDetectedService();
                $service->Deserialize($item);
                $list[] = $service;
            }
            return $list;
        }
        return parent::getValue($classKey, $value);
    }

    public function __toString()
    {
        $join = function ($list) {
            return $list === null ? "NULL" : "[" . implode(", ", array_map('strval', $list)) . "]";
        };
        return "ZBDomainDetectedServices{" .
            "integrations=" . $join($this->integrations) . ", " .
            "services=" . $join($this->services) . "}";
    }
}
