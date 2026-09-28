<?php
declare(strict_types=1);
// Process-local and not configurable by an HTTP request or application user.
// Tests may override publicationRequest with a fake, never use its real transport.
if (!defined('PUBLICATION_TEST_NO_NETWORK')) define('PUBLICATION_TEST_NO_NETWORK', true);
