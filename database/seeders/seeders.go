package seeders

import (
	"context"

	laravel "go.laravel.com"

	"github.com/reusserdesign/laravel-go-mongodb/document"

	"app/database/factories"
	"app/models"
)

var All = []laravel.Seeder{
	{Name: "database", Run: database},
}

// The factory only builds the struct: its Create writes to SQL, so the user is
// stored with the MongoDB document package.
func database(ctx context.Context) error {
	user := factories.User.Make(ctx, func(user *models.User) {
		user.Name = "Test User"
		user.Email = "test@example.com"
	})

	return document.Create(ctx, &user)
}
