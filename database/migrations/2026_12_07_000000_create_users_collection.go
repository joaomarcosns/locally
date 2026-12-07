package migrations

import (
	"context"

	"github.com/reusserdesign/laravel-go-mongodb/schema"
)

func createUsersCollection(ctx context.Context) error {
	return schema.Create(ctx, "users", func(c *schema.Blueprint) {
		c.Unique("email")
	})
}
