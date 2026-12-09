package main

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestSignalUsesScopedToken(t *testing.T) {
	server := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, req *http.Request) {
		if req.Method != "POST" || req.URL.Path != "/monitor/index.php" || req.URL.Query().Get("api") != "v1/signal" {
			t.Error("unexpected method or endpoint")
		}
		if req.Header.Get("Authorization") != "Bearer "+string(makeToken()) {
			t.Error("wrong bearer")
		}
		var got signal
		if err := json.NewDecoder(req.Body).Decode(&got); err != nil || got.Metrics.Scope != "host" {
			t.Error("metrics missing")
		}
		w.WriteHeader(http.StatusOK)
	}))
	defer server.Close()
	c := config{Server: server.URL + "/monitor", Token: string(makeToken()), IntervalSeconds: 60}
	target, err := c.endpoint()
	if err != nil {
		t.Fatal(err)
	}
	if err := send(server.Client(), target, c.Token, metrics{Scope: "host"}); err != nil {
		t.Fatal(err)
	}
}

func TestEndpointRejectsPlaintextAndCredentials(t *testing.T) {
	for _, url := range []string{"http://example.net", "https://user:pass@example.net", "https://example.net/?a=1"} {
		c := config{Server: url, Token: string(makeToken())}
		if _, err := c.endpoint(); err == nil {
			t.Fatalf("accepted %s", url)
		}
	}
}

func makeToken() []byte {
	token := make([]byte, 64)
	for i := range token {
		token[i] = 'a'
	}
	return token
}
