<?php

namespace ZeroBounce\SDK;

/**
 * One service or integration detected for a domain (domain_detected_services).
 */
class ZBDetectedService extends ZBResponse
{
    /** @var string|null Display name, e.g. "Shopify". */
    public $name;

    /** @var string|null Stable identifier, e.g. "shopify". */
    public $key;

    /** @var string|null Grouping, e.g. "Developer & Cloud". */
    public $category;

    protected function fieldTypes()
    {
        return array(
            'name' => array('string'),
            'key' => array('string'),
            'category' => array('string'),
        );
    }

    public function __toString()
    {
        return "ZBDetectedService{" .
            "name=" . $this->stringField($this->name) . ", " .
            "key=" . $this->stringField($this->key) . ", " .
            "category=" . $this->stringField($this->category) . "}";
    }
}
