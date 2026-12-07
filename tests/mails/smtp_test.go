package mails_test

import (
	"io"
	"net"
	"net/textproto"
	"slices"
	"strings"
	"testing"

	"go.laravel.com/mail"

	"app/mails"
)

func TestSMTPSendsToEveryRecipient(t *testing.T) {
	listener, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer listener.Close()

	type received struct {
		from, data string
		to         []string
	}
	done := make(chan received, 1)
	go func() {
		conn, err := listener.Accept()
		if err != nil {
			return
		}
		defer conn.Close()
		text := textproto.NewConn(conn)
		var got received
		text.PrintfLine("220 fake")
		for {
			line, err := text.ReadLine()
			if err != nil {
				return
			}
			switch cmd := strings.ToUpper(strings.SplitN(line, " ", 2)[0]); {
			case cmd == "EHLO" || cmd == "HELO":
				text.PrintfLine("250 fake")
			case strings.HasPrefix(strings.ToUpper(line), "MAIL FROM:"):
				got.from = strings.Trim(line[len("MAIL FROM:"):], "<>")
				text.PrintfLine("250 ok")
			case strings.HasPrefix(strings.ToUpper(line), "RCPT TO:"):
				got.to = append(got.to, strings.Trim(line[len("RCPT TO:"):], "<>"))
				text.PrintfLine("250 ok")
			case cmd == "DATA":
				text.PrintfLine("354 go")
				data, _ := io.ReadAll(text.DotReader())
				got.data = string(data)
				text.PrintfLine("250 queued")
			case cmd == "QUIT":
				text.PrintfLine("221 bye")
				done <- got
				return
			default:
				text.PrintfLine("250 ok")
			}
		}
	}()

	email := &mail.Email{
		ID:      "0190b1d6-0000-7000-8000-000000000000",
		From:    mail.Address{Email: "no-reply@locally.test"},
		To:      []mail.Address{{Email: "ana@example.com"}},
		CC:      []mail.Address{{Email: "bia@example.com"}},
		BCC:     []mail.Address{{Email: "caio@example.com"}},
		Subject: "Welcome",
		Text:    "Hello",
	}
	if err := (mails.SMTP{Addr: listener.Addr().String()}).Send(t.Context(), email); err != nil {
		t.Fatal(err)
	}

	got := <-done
	if got.from != "no-reply@locally.test" {
		t.Errorf("MAIL FROM = %q", got.from)
	}
	if want := []string{"ana@example.com", "bia@example.com", "caio@example.com"}; !slices.Equal(got.to, want) {
		t.Errorf("RCPT TO = %v, want %v", got.to, want)
	}
	if !strings.Contains(got.data, "Subject: Welcome") || strings.Contains(got.data, "caio@example.com") {
		t.Errorf("message must carry the subject and hide BCC:\n%s", got.data)
	}
}
