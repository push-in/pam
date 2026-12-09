<?php

declare(strict_types=1);

namespace Nimbus\Permission;

/**
 * Any subject string with the `HasRoles` helpers, for principals that are not entities
 * (service accounts, API clients) or code that only has the token identifier:
 * `(new PermissionSubject('client:billing'))->hasPermissionTo('invoices.read')`.
 */
final readonly class PermissionSubject
{
    use HasRoles;

    public function __construct(private string $subject)
    {
        if ($subject === '' || strlen($subject) > 191) {
            throw new \InvalidArgumentException('A subject has 1 to 191 characters.');
        }
    }

    public function permissionSubject(): string
    {
        return $this->subject;
    }
}
