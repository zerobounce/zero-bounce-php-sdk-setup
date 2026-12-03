<?php

namespace ZeroBounce\SDK;

class ZBValidateResponse extends ZBResponse
{
    /**
     * The email address you are validating.
     * @var string|null
     */
    public $address;

    /**
     * [valid, invalid, catch-all, unknown, spamtrap, abuse, do_not_mail]
     * @var string|null
     * @see ZBValidateStatus
     */
    public $status;

    /**
     * [antispam_system, greylisted, mail_server_temporary_error, forcible_disconnect, mail_server_did_not_respond,
     * timeout_exceeded, failed_smtp_connection, mailbox_quota_exceeded, exception_occurred, possible_traps,
     * role_based, global_suppression, mailbox_not_found, no_dns_entries, failed_syntax_check, possible_typo,
     * unroutable_ip_address, leading_period_removed, does_not_accept_mail, alias_address,
     * role_based_catch_all, disposable, toxic]
     * @var string|null
     * @see ZBValidateSubStatus
     */
    public $subStatus;

    /**
     * The portion of the email address before the "@" symbol.
     * @var string|null
     */
    public $account;

    /**
     * The portion of the email address after the "@" symbol.
     * @var string|null
     */
    public $domain;

    /**
     * Suggestive Fix for an email typo
     * @var string|null
     */
    public $didYouMean;

    /** @var string|null */
    public $activeInDays;

    /** @var string|null */
    public $activeFirstSeen;

    /**
     * Age of the email domain in days or [null].
     * @var string|null
     */
    public $domainAgeDays;

    /**
     * [true/false] If the email comes from a free provider.
     * @var bool|null
     */
    public $freeEmail;

    /**
     * [true/false] Does the domain have an MX record.
     * @var bool|null
     */
    public $mxFound;

    /**
     * The preferred MX record of the domain
     * @var string|null
     */
    public $mxRecord;

    /**
     * The SMTP Provider of the email or [null] [BETA].
     * @var string|null
     */
    public $smtpProvider;

    /**
     * [true/false or null] Is the domain name a catch-all (the domain email server responds with valid to any SMTP checks and emailing to an invalid might not bounce)?
     * @var bool|null
     */
    public $catchallDomain;

    /**
     * The first name of the owner of the email when available or [null].
     * @var string|null
     */
    public $firstName;

    /**
     * The last name of the owner of the email when available or [null].
     * @var string|null
     */
    public $lastName;

    /**
     * The gender of the owner of the email when available or [null].
     * @var string|null
     */
    public $gender;

    /**
     * The city of the IP passed in.
     * @var string|null
     */
    public $city;

    /**
     * The region/state of the IP passed in.
     * @var string|null
     */
    public $region;

    /**
     * The zipcode of the IP passed in.
     * @var string|null
     */
    public $zipcode;

    /**
     * The country of the IP passed in.
     * @var string|null
     */
    public $country;

    /**
     * The UTC time the email was validated.
     * @var string|null
     */
    public $processedAt;

    /**
     * With domainInfo: whether the domain has a website ("true", "false" or "unchecked").
     * @var string|null
     */
    public $domainWebsiteExists;

    /**
     * With domainInfo: the WHOIS registrant company, "not_found"
     * or "unchecked".
     * @var string|null
     */
    public $domainRegistrantCompanyName;

    /**
     * With domainInfo and awaitDomainInfo: the services and integrations detected
     * for the domain, or null when the API did not send them.
     * @var ZBDomainDetectedServices|null
     */
    public $domainDetectedServices;

    /**
     * Set instead of a result while greylist processing is still running; validate
     * again later to pick it up. Read from the API's "Message" key, which
     * ZBResponse camel-cases to this property.
     * @var string|null
     */
    public $message;

    /**
     * @var string|null
     */
    public $error;


    /**
     * @param string $key
     * @return mixed|string
     */
    public function getClassKey($key)
    {
        if ($key === "firstname") {
            return "firstName";
        }
        if ($key === "lastname") {
            return "lastName";
        }
        return parent::getClassKey($key);
    }

    protected function fieldTypes()
    {
        return array(
            'address' => array('string'),
            'status' => array('string'),
            'sub_status' => array('string'),
            'account' => array('string'),
            'domain' => array('string'),
            'did_you_mean' => array('string'),
            'domain_age_days' => array('string'),
            'active_in_days' => array('string'),
            'active_first_seen' => array('string'),
            'free_email' => array('bool', 'string'),
            'mx_found' => array('bool', 'string'),
            'mx_record' => array('string'),
            'smtp_provider' => array('string'),
            'catchall_domain' => array('bool', 'string'),
            'firstname' => array('string'),
            'lastname' => array('string'),
            'gender' => array('string'),
            'city' => array('string'),
            'region' => array('string'),
            'zipcode' => array('string'),
            'country' => array('string'),
            'processed_at' => array('string'),
            'domain_website_exists' => array('string'),
            'domain_registrant_company_name' => array('string'),
            'Message' => array('string'),
            'message' => array('string'),
            'error' => array('string'),
        );
    }

    protected function objectShapes()
    {
        return array('domain_detected_services' => new ZBDomainDetectedServices());
    }

    /**
     * address and status, except in the greylist answer {"Message": "..."},
     * which is a result without either.
     */
    protected function requiredFields(array $json)
    {
        $greylist = (isset($json['Message']) && is_string($json['Message']))
            || (isset($json['message']) && is_string($json['message']));
        if ($greylist && !array_key_exists('address', $json) && !array_key_exists('status', $json)) {
            return array();
        }
        return array('address', 'status');
    }

    public function getValue($classKey, $value)
    {
        // A value this SDK version does not know is kept as the API sent it,
        // so a new status is not lost; null becomes the empty default.
        if ($classKey === "status") {
            if ($value === null) {
                return ZBValidateStatus::__default;
            }
            return ZBValidateStatus::getByValue($value) ?? (string)$value;
        }
        if ($classKey === "subStatus") {
            if ($value === null) {
                return ZBValidateSubStatus::__default;
            }
            return ZBValidateSubStatus::getByValue($value) ?? (string)$value;
        }
        if ($classKey === "domainDetectedServices") {
            if (!is_array($value)) {
                return null;
            }
            $services = new ZBDomainDetectedServices();
            $services->Deserialize($value);
            return $services;
        }
        return parent::getValue($classKey, $value);
    }

    protected function boolFields()
    {
        return array('freeEmail', 'mxFound', 'catchallDomain');
    }

    public function __toString()
    {
        return "ZBValidateResponse{" .
            "address=" . $this->address . ", " .
            "status=" . $this->status . ", " .
            "subStatus=" . $this->subStatus . ", " .
            "account=" . $this->stringField($this->account) . ", " .
            "domain=" . $this->stringField($this->domain) . ", " .
            "didYouMean=" . $this->stringField($this->didYouMean) . ", " .
            "activeInDays=" . $this->stringField($this->activeInDays) . ", " .
            "activeFirstSeen=" . $this->stringField($this->activeFirstSeen) . ", " .
            "domainAgeDays=" . $this->stringField($this->domainAgeDays) . ", " .
            "freeEmail=" . $this->boolField($this->freeEmail) . ", " .
            "mxFound=" . $this->boolField($this->mxFound) . ", " .
            "mxRecord=" . $this->stringField($this->mxRecord) . ", " .
            "smtpProvider=" . $this->stringField($this->smtpProvider) . ", " .
            "catchallDomain=" . $this->boolField($this->catchallDomain) . ", " .
            "firstName=" . $this->stringField($this->firstName) . ", " .
            "lastName=" . $this->stringField($this->lastName) . ", " .
            "gender=" . $this->stringField($this->gender) . ", " .
            "city=" . $this->stringField($this->city) . ", " .
            "region=" . $this->stringField($this->region) . ", " .
            "zipCode=" . $this->stringField($this->zipcode) . ", " .
            "country=" . $this->stringField($this->country) . ", " .
            "processedAt=" . $this->stringField($this->processedAt) . ", " .
            "domainWebsiteExists=" . $this->stringField($this->domainWebsiteExists) . ", " .
            "domainRegistrantCompanyName=" . $this->stringField($this->domainRegistrantCompanyName) . ", " .
            "domainDetectedServices=" . ($this->domainDetectedServices === null ? "NULL" : $this->domainDetectedServices) . ", " .
            "message=" . $this->stringField($this->message) . ", " .
            "error=" . $this->stringField($this->error) . "}";
    }
}
