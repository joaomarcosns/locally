package mails

import (
	"context"
	"net/smtp"

	"go.laravel.com/mail"
)

// SMTP delivers email to a plain SMTP server. Laravel for Go ships no SMTP
// mailer; locally this points at Mailpit.
// shortcut: no auth or TLS, upgrade before pointing it at a real relay.
type SMTP struct {
	Addr string // host:port
}

func (s SMTP) Send(ctx context.Context, email *mail.Email) error {
	message, err := email.MIME(ctx)
	if err != nil {
		return err
	}

	var recipients []string
	for _, list := range [][]mail.Address{email.To, email.CC, email.BCC} {
		for _, address := range list {
			recipients = append(recipients, address.Email)
		}
	}

	return smtp.SendMail(s.Addr, nil, email.From.Email, recipients, message)
}
