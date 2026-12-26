<?php

namespace Wallabag\SiteConfig;

/**
 * Authentication configuration for a site.
 */
class SiteConfig
{
    /**
     * The site's host name.
     *
     * @var string
     */
    protected $host;

    /**
     * If the site requires a loogin or not.
     *
     * @var bool
     */
    protected $requiresLogin;

    /**
     * XPath query used to check if the user was logged in or not.
     *
     * @var string
     */
    protected $notLoggedInXpath;

    /**
     * URI login data must be sent to.
     *
     * @var string
     */
    protected $loginUri;

    /**
     * Name of the username field.
     *
     * @var string
     */
    protected $usernameField;

    /**
     * Name of the password field.
     *
     * @var string
     */
    protected $passwordField;

    /**
     * Associative array of extra fields to send with the form.
     *
     * @var array
     */
    protected $extraFields = [];

    /**
     * Username to use for login.
     *
     * @var string
     */
    protected $username;

    /**
     * Password to use for login.
     *
     * @var string
     */
    protected $password;

    /**
     * Associative array of HTTP headers to send with the form.
     *
     * @var array
     */
    protected $httpHeaders = [];

    /**
     * SiteConfig constructor. Sets the properties by name given a hash.
     *
     * @throws \InvalidArgumentException if a property doesn't exist
     */
    public function __construct(array $properties = [])
    {
        foreach ($properties as $propertyName => $propertyValue) {
            if (!property_exists($this, $propertyName)) {
                throw new \InvalidArgumentException('Unknown property: "' . $propertyName . '"');
            }

            $this->{$propertyName} = $propertyValue;
        }
    }

    /**
     * @return bool
     */
    public function requiresLogin()
    {
        return $this->requiresLogin;
    }

    /**
     * @param bool $requiresLogin
     */
    public function setRequiresLogin($requiresLogin): static
    {
        $this->requiresLogin = $requiresLogin;

        return $this;
    }

    /**
     * @return string
     */
    public function getNotLoggedInXpath()
    {
        return $this->notLoggedInXpath;
    }

    /**
     * @param string $notLoggedInXpath
     */
    public function setNotLoggedInXpath($notLoggedInXpath): static
    {
        $this->notLoggedInXpath = $notLoggedInXpath;

        return $this;
    }

    /**
     * @return string
     */
    public function getLoginUri()
    {
        return $this->loginUri;
    }

    /**
     * @param string $loginUri
     */
    public function setLoginUri($loginUri): static
    {
        $this->loginUri = $loginUri;

        return $this;
    }

    /**
     * @return string
     */
    public function getUsernameField()
    {
        return $this->usernameField;
    }

    /**
     * @param string $usernameField
     */
    public function setUsernameField($usernameField): static
    {
        $this->usernameField = $usernameField;

        return $this;
    }

    /**
     * @return string
     */
    public function getPasswordField()
    {
        return $this->passwordField;
    }

    /**
     * @param string $passwordField
     */
    public function setPasswordField($passwordField): static
    {
        $this->passwordField = $passwordField;

        return $this;
    }

    /**
     * @return array
     */
    public function getExtraFields()
    {
        return $this->extraFields;
    }

    /**
     * @param array $extraFields
     */
    public function setExtraFields($extraFields): static
    {
        $this->extraFields = $extraFields;

        return $this;
    }

    /**
     * @return string
     */
    public function getHost()
    {
        return $this->host;
    }

    /**
     * @param string $host
     */
    public function setHost($host): static
    {
        $this->host = $host;

        return $this;
    }

    public function getUsername()
    {
        return $this->username;
    }

    public function setUsername($username): static
    {
        $this->username = $username;

        return $this;
    }

    /**
     * @return string
     */
    public function getPassword()
    {
        return $this->password;
    }

    /**
     * @param string $password
     */
    public function setPassword($password): static
    {
        $this->password = $password;

        return $this;
    }

    public function getHttpHeaders(): array
    {
        return $this->httpHeaders;
    }

    public function setHttpHeaders(array $httpHeaders): self
    {
        $this->httpHeaders = $httpHeaders;

        return $this;
    }
}
