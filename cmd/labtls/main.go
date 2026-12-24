// Command labtls adds TLS in front of a plain server. Tests only.
//
//	labtls imap-server:143 [web-server:80]
package main

import (
	"crypto/tls"
	"io"
	"log"
	"net"
	"os"
)

func main() {
	cert, err := tls.LoadX509KeyPair("/cert.pem", "/key.pem")
	if err != nil {
		log.Fatal(err)
	}
	if len(os.Args) > 2 {
		go serve(cert, ":443", os.Args[2])
	}
	serve(cert, ":993", os.Args[1])
}

func serve(cert tls.Certificate, listen, target string) {
	ln, err := tls.Listen("tcp", listen, &tls.Config{Certificates: []tls.Certificate{cert}})
	if err != nil {
		log.Fatal(err)
	}
	for {
		c, err := ln.Accept()
		if err != nil {
			log.Fatal(err)
		}
		go func() {
			defer c.Close()
			u, err := net.Dial("tcp", target)
			if err != nil {
				return
			}
			defer u.Close()
			go func() { io.Copy(u, c); u.Close() }()
			io.Copy(c, u)
		}()
	}
}
