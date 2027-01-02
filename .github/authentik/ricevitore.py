"""Riceve gli avvisi di uscita di Authentik: POST li tiene da parte, GET li consegna una volta."""
import json
from http.server import BaseHTTPRequestHandler, HTTPServer

avvisi = []


class Ricevitore(BaseHTTPRequestHandler):
    def do_POST(self):
        avvisi.append(self.rfile.read(int(self.headers.get("Content-Length", 0))).decode())
        self.rispondi("")

    def do_GET(self):
        self.rispondi(json.dumps(avvisi))
        avvisi.clear()

    def rispondi(self, testo):
        self.send_response(200)
        self.send_header("Content-Length", str(len(testo)))
        self.end_headers()
        self.wfile.write(testo.encode())

    def log_message(self, *_):
        pass


HTTPServer(("0.0.0.0", 8089), Ricevitore).serve_forever()
