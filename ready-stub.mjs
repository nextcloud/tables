import http from 'node:http'
http.createServer((_, res) => res.end('ok')).listen(18205, '127.0.0.1')
