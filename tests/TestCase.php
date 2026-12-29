<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Tests start from unpublished legal documents, whatever the
        // shipped config/legal.php says, so a test user doesn't need
        // recorded consents to count as eligible. Tests about consent
        // publish the documents themselves (see the Config::set calls in
        // the auth, eligibility, dashboard and referral tests).
        // tests/Feature/LegalPageTest.php checks the shipped values.
        config()->set('legal.documents.terms.published', false);
        config()->set('legal.documents.privacy.published', false);
    }
}
