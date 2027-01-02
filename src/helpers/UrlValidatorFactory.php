<?php

declare(strict_types=1);

namespace Selfoss\helpers;

use CraftCms\UrlValidator\UrlValidator;

final readonly class UrlValidatorFactory {
    public function __construct(
        private Configuration $configuration,
    ) {
    }

    public function create(): ?UrlValidator {
        if ($this->configuration->insecureAllowedPrivateHosts === '*') {
            return null;
        }

        $allowedPrivateHosts = $this->configuration->insecureAllowedPrivateHosts !== ''
            ? explode(',', $this->configuration->insecureAllowedPrivateHosts)
            : [];

        return new UrlValidator(
            options: [
                'allowedPrivateHosts' => $allowedPrivateHosts,
                'allowLoopbackForPrivateHosts' => $this->configuration->insecureAllowLoopbackForPrivateHosts,
            ],
        );
    }
}
