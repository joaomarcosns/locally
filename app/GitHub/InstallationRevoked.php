<?php

namespace App\GitHub;

/** The GitHub App was uninstalled or suspended: retrying cannot help until someone connects again. */
class InstallationRevoked extends GitHubException {}
