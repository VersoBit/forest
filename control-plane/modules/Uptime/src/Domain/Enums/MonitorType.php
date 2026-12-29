<?php

namespace Forest\Uptime\Domain\Enums;

enum MonitorType: string
{
    /** GET a URL: expected status, optional keyword. */
    case Http = 'http';
    /** Open a TCP connection to host:port. */
    case Tcp = 'tcp';
    /** TLS handshake only, chain inspected. */
    case Tls = 'tls';
}
