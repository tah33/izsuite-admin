<?php

namespace App\Services\Shared;

use Illuminate\Support\Str;

/**
 * What a domain's DNS says now (Doc 19 section 19.5): the TXT records of a
 * name, and whether it leads where another does. Resolved by the container,
 * so tests say what a name holds without reaching the network.
 */
class DomainDns
{
    /** @return list<string> the TXT records of $name - none when it has none, or cannot be read. */
    public function txt(string $name): array
    {
        return array_values(array_filter(array_column($this->records($name, DNS_TXT), 'txt')));
    }

    /** Whether $name leads where $target does: by a CNAME to it, or - a domain itself, which takes none - by an address of its own. */
    public function leadsTo(string $name, string $target): bool
    {
        $aliases = array_map(fn (string $alias) => rtrim(Str::lower($alias), '.'), array_column($this->records($name, DNS_CNAME), 'target'));

        return in_array(rtrim(Str::lower($target), '.'), $aliases, true)
            || array_intersect($this->addresses($name), $this->addresses($target)) !== [];
    }

    /** @return list<string> the IPv4 and IPv6 addresses $name leads to */
    private function addresses(string $name): array
    {
        $records = $this->records($name, DNS_A | DNS_AAAA);

        return [...array_column($records, 'ip'), ...array_column($records, 'ipv6')];
    }

    private function records(string $name, int $type): array
    {
        $records = @dns_get_record($name, $type);

        return is_array($records) ? $records : [];
    }
}
