package models

import (
	"context"
	"strings"
	"time"

	mongodb "github.com/reusserdesign/laravel-go-mongodb"
	"github.com/reusserdesign/laravel-go-mongodb/document"
	"go.laravel.com/auth"
)

// Users loads accounts from MongoDB for sessions, password resets, and email
// verification. The framework's default provider queries a SQL table.
type Users struct{}

var (
	_ auth.Users[User]         = Users{}
	_ auth.EmailVerifier[User] = Users{}
)

func (Users) Find(ctx context.Context, id string) (*User, error) {
	user, err := document.Find[User](ctx, id)

	return auth.Found(&user, err)
}

func (Users) FindForLogin(ctx context.Context, email string) (*User, error) {
	user, err := document.Query[User]().WhereEq("email", strings.ToLower(email)).First(ctx)

	return auth.Found(&user, err)
}

func (Users) UpdatePassword(ctx context.Context, user *User, hash string) error {
	return document.Update(ctx, user, mongodb.Values{"password": hash})
}

func (Users) UpdateRememberToken(ctx context.Context, user *User, token string) error {
	return document.Update(ctx, user, mongodb.Values{"remember_token": token})
}

func (Users) MarkEmailAsVerified(ctx context.Context, user *User) error {
	return document.Update(ctx, user, mongodb.Values{"email_verified_at": time.Now()})
}
