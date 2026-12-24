<?php
/*
 * Connections to a host that has both an IPv4 and an IPv6 address, of
 * which only one works. Php streams and the mysql driver try the
 * addresses one after the other, and a first address that swallows
 * packets uses up the whole timeout. Curl tries both families side by
 * side (RFC 8305), so it is asked for the address that answers.
 */

/* An IPv6 address needs brackets in a url and in a mysql dsn. */
function tbBracketIp($host)
{
    return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
        ? $host : '['.$host.']';
}

/* The address of $host that accepts a connection on $port, or ''. */
function tbReachableIp($host, $port, $seconds=5)
{
    $ch = curl_init('http://'.tbBracketIp($host).':'.intval($port).'/');
    curl_setopt_array($ch, array(
        CURLOPT_CONNECT_ONLY => true,
        CURLOPT_CONNECTTIMEOUT => $seconds,
        CURLOPT_PROXY => '',
    ));
    $ok = curl_exec($ch);
    $ip = $ok ? (string)curl_getinfo($ch, CURLINFO_PRIMARY_IP) : '';
    unset($ch);
    return $ip;
}

/*
 * stream_socket_client() for tcp:// and tls://. The certificate is
 * checked against the name, also when the connection goes to an ip.
 */
function tbStreamConnect($scheme, $host, $port, $ssl, &$error)
{
    $host = trim($host, '[]');
    $ssl += array('peer_name' => $host);
    $context = stream_context_create(array('ssl' => $ssl));
    $open = function ($to) use ($scheme, $port, $context, &$error) {
        $error = '';
        $s = @stream_socket_client($scheme.'://'.tbBracketIp($to).':'.
            intval($port), $errno, $error, 5, STREAM_CLIENT_CONNECT,
            $context);
        if ($s === false && $error === '')
            $error = 'the name could not be resolved';
        return $s;
    };
    $s = $open($host);
    if ($s !== false || filter_var($host, FILTER_VALIDATE_IP) !== false)
        return $s;
    $first = $error;
    $ip = tbReachableIp($host, $port);
    if ($ip !== '')
        return $open($ip);
    $error = $first;
    return false;
}
