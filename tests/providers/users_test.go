package providers_test

import (
	"testing"

	"github.com/reusserdesign/laravel-go-mongodb/document"
	"github.com/reusserdesign/laravel-go-mongodb/mongodbtest"

	"app/models"
	"app/providers"
)

func TestUsersFindsAccountsStoredInMongoDB(t *testing.T) {
	ctx := mongodbtest.Context(t)
	user := models.User{Name: "Ana", Email: "ana@example.com", Password: "hash"}
	if err := document.Create(ctx, &user); err != nil {
		t.Fatal(err)
	}
	users := providers.Users{}

	byID, err := users.Find(ctx, user.ID)
	if err != nil || byID == nil || byID.Email != "ana@example.com" {
		t.Fatalf("Find(%q) = %v, %v", user.ID, byID, err)
	}

	byEmail, err := users.FindForLogin(ctx, "ANA@example.com")
	if err != nil || byEmail == nil || byEmail.ID != user.ID {
		t.Fatalf("FindForLogin is case-insensitive on input: got %v, %v", byEmail, err)
	}

	missing, err := users.FindForLogin(ctx, "nobody@example.com")
	if err != nil || missing != nil {
		t.Fatalf("FindForLogin(unknown) = %v, %v; want nil, nil", missing, err)
	}

	if err := users.UpdatePassword(ctx, &user, "new-hash"); err != nil {
		t.Fatal(err)
	}
	if err := users.MarkEmailAsVerified(ctx, &user); err != nil {
		t.Fatal(err)
	}
	stored, err := document.Find[models.User](ctx, user.ID)
	if err != nil || stored.Password != "new-hash" || stored.EmailVerifiedAt == nil {
		t.Fatalf("stored user = %+v, %v", stored, err)
	}
}
