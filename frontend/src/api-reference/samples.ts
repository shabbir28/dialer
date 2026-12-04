import type { Entry } from './spec'

export const languages = ['Shell', 'Node', 'Ruby', 'PHP', 'Python'] as const
export type Language = (typeof languages)[number]
export type KeyHeader = 'X-API-Key' | 'Authorization'

const quote = (text: string) => "'" + text.replaceAll('\\', '\\\\').replaceAll("'", "\\'") + "'"
const shell = (text: string) => "'" + text.replaceAll("'", "'\\''") + "'"

// Samples never contain the key typed into the page, so copied code cannot leak it.
export function sample(language: Language, entry: Entry, url: string, body: string, keyHeader: KeyHeader) {
  const method = entry.method.toUpperCase()
  const unsafe = entry.method !== 'get'
  const headers: [string, string][] = [['Accept', 'application/json']]
  const key = entry.auth === 'API key'
  if (entry.auth === 'Browser session' && unsafe) headers.push(['X-XSRF-TOKEN', 'YOUR_SESSION_CSRF_TOKEN'])
  if (body) headers.push(['Content-Type', 'application/json'])
  const prefix = keyHeader === 'Authorization' ? 'Bearer ' : ''
  const session = entry.auth === 'Browser session'

  if (language === 'Shell') {
    const all: [string, string][] = key ? [...headers, [keyHeader, prefix + 'YOUR_API_KEY']] : headers
    return [
      'curl --globoff --request ' + method,
      '     --url ' + shell(url),
      ...all.map(([n, v]) => '     --header ' + shell(n + ': ' + v)),
      ...(session ? ['     --cookie cookies.txt'] : []),
      ...(body ? ['     --data ' + shell(body)] : []),
    ].join(' \\\n')
  }
  if (language === 'Node')
    return [
      ...(key ? ['const apiKey = process.env.DIALER_API_KEY'] : []),
      ...(session ? ['// Run in the signed-in browser so the session cookie is sent.'] : []),
      'const response = await fetch(' + JSON.stringify(url) + ', {',
      '  method: ' + JSON.stringify(method) + ',',
      ...(session ? ["  credentials: 'include',"] : []),
      '  headers: {',
      ...headers.map(([n, v]) => '    ' + quote(n) + ': ' + quote(v) + ','),
      ...(key ? ['    ' + quote(keyHeader) + ': ' + (prefix ? '`Bearer ${apiKey}`' : 'apiKey') + ','] : []),
      '  },',
      ...(body ? ['  body: ' + JSON.stringify(body) + ','] : []),
      '})',
      'console.log(await response.json())',
    ].join('\n')
  const cookie = session ? ['# Requires the cookies of a signed-in browser session.'] : []
  if (language === 'Ruby')
    return [
      ...cookie,
      "require 'net/http'",
      '',
      'uri = URI(' + quote(url) + ')',
      'request = Net::HTTP::' + method.charAt(0) + method.slice(1).toLowerCase() + '.new(uri)',
      ...headers.map(([n, v]) => 'request[' + quote(n) + '] = ' + quote(v)),
      ...(key ? ['request[' + quote(keyHeader) + '] = ' + (prefix ? '"Bearer #{ENV[\'DIALER_API_KEY\']}"' : "ENV['DIALER_API_KEY']")] : []),
      ...(body ? ['request.body = ' + quote(body)] : []),
      'response = Net::HTTP.start(uri.host, uri.port, use_ssl: uri.scheme == \'https\') { |http| http.request(request) }',
      'puts response.body',
    ].join('\n')
  if (language === 'PHP')
    return [
      '<?php',
      ...(session ? ['// Requires the cookies of a signed-in browser session.'] : []),
      '$ch = curl_init(' + quote(url) + ');',
      'curl_setopt_array($ch, [',
      '    CURLOPT_CUSTOMREQUEST => ' + quote(method) + ',',
      '    CURLOPT_RETURNTRANSFER => true,',
      '    CURLOPT_HTTPHEADER => [',
      ...headers.map(([n, v]) => '        ' + quote(n + ': ' + v) + ','),
      ...(key ? ['        ' + quote(keyHeader + ': ' + prefix) + " . getenv('DIALER_API_KEY'),"] : []),
      '    ],',
      ...(body ? ['    CURLOPT_POSTFIELDS => ' + quote(body) + ','] : []),
      ']);',
      'echo curl_exec($ch);',
    ].join('\n')
  return [
    ...cookie,
    ...(key ? ['import os'] : []),
    'import requests',
    '',
    'headers = {',
    ...headers.map(([n, v]) => '    ' + quote(n) + ': ' + quote(v) + ','),
    ...(key ? ['    ' + quote(keyHeader) + ': ' + (prefix ? "'Bearer ' + " : '') + "os.environ['DIALER_API_KEY'],"] : []),
    '}',
    'response = requests.request(' + quote(method) + ', ' + quote(url) + ', headers=headers' + (body ? ', data=' + JSON.stringify(body) : '') + ')',
    'print(response.text)',
  ].join('\n')
}
