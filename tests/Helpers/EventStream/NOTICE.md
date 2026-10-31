# AWS event stream test vectors

The `positive-*` and `negative-*` files are AWS's event stream encoding test vectors (each encoded message as `.bin`,
its decoded form or expected error as `.json`), copied unchanged from the AWS SDK for Go's
`private/protocol/eventstream/testdata/{encoded,decoded}/{positive,negative}` (https://github.com/aws/aws-sdk-go),
under the Apache License 2.0, a copy of which is in `LICENSE` beside this file. The AWS SDK for Go's notice reads:

```
AWS SDK for Go
Copyright 2015 Amazon.com, Inc. or its affiliates. All Rights Reserved.
Copyright 2014-2015 Stripe, Inc.
```
