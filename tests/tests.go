package tests

import (
	"testing"

	laravel "go.laravel.com"
	"go.laravel.com/laraveltest"

	"github.com/reusserdesign/laravel-go-mongodb/mongodbtest"

	"app/bootstrap"
)

// New boots the application with MongoDB in memory, or on a fresh database of
// LARAVEL_GO_MONGODB_TEST_URI's server when that is set.
func New(t testing.TB, with ...laraveltest.Option) *laraveltest.Client {
	with = append([]laraveltest.Option{
		laraveltest.Env(map[string]string{
			"APP_ENV":              "testing",
			"APP_DEBUG":            "true",
			"BCRYPT_ROUNDS":        "4",
			"BROADCAST_CONNECTION": "discard",
			"CACHE_STORE":          "memory",
			"DATABASE_URL":         "",
			"FEATURE_STORE":        "memory",
			"INERTIA_SSR":          "false",
			"MAIL_MAILER":          "log",
			"MONGODB_URI":          "mongodb://127.0.0.1:27017/locally_testing",
			"OTEL_SDK_DISABLED":    "true",
			"QUEUE_CONNECTION":     "sync",
			"SEARCH_ENGINE":        "database",
			"SESSION_DRIVER":       "memory",
			"SMS_SENDER":           "log",
			"WORKFLOW_STORE":       "memory",
		}),
	}, with...)

	options := bootstrap.Options()
	options.Packages = []laravel.Package{bootstrap.Mongo(mongodbtest.Database(t))}

	return laraveltest.New(t, options, with...)
}
