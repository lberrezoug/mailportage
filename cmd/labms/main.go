// Command labms imitates the Microsoft token service for the tests: tokens are
// short, and the mail server asks here whether one is still valid.
package main

import (
	"encoding/json"
	"fmt"
	"log"
	"net/http"
	"os"
	"strconv"
	"sync"
	"time"
)

func main() {
	life, err := strconv.Atoi(os.Args[1])
	if err != nil {
		log.Fatal(err)
	}
	var mu sync.Mutex
	n, revoked := 0, false
	expires := map[string]time.Time{}
	reply := func(w http.ResponseWriter, status int, v any) {
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(status)
		json.NewEncoder(w).Encode(v)
	}
	http.HandleFunc("POST /{directory}/oauth2/v2.0/token", func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		if revoked || r.FormValue("client_secret") != "lab-client-secret" {
			reply(w, 401, map[string]string{"error": "invalid_client", "error_description": "AADSTS7000215: Invalid client secret provided."})
			return
		}
		n++
		t := fmt.Sprintf("lab-token-%d", n)
		expires[t] = time.Now().Add(time.Duration(life) * time.Second)
		reply(w, 200, map[string]any{"token_type": "Bearer", "expires_in": life, "access_token": t})
	})
	http.HandleFunc("/introspect", func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		reply(w, 200, map[string]any{"active": time.Now().Before(expires[r.FormValue("token")]), "email": "cloud@source.test"})
	})
	http.HandleFunc("/issued", func(w http.ResponseWriter, _ *http.Request) { mu.Lock(); defer mu.Unlock(); fmt.Fprint(w, n) })
	http.HandleFunc("/revoke", func(http.ResponseWriter, *http.Request) { mu.Lock(); defer mu.Unlock(); revoked = true })
	log.Fatal(http.ListenAndServe(":80", nil))
}
