using System.Text.Json;
using TarotGen.Plugin.Core;

namespace TarotGen.Plugin.Tests;

public class ErrorMessageTests
{
    [Fact]
    public void AProblemsDetailIsTheMessage()
    {
        var body = FakeServer.Fixture("problem-draw-key-revoked.json");
        Assert.Equal("This draw key is no longer valid. Get a new one from the plugin.", ErrorMessage.From(401, body));
    }

    [Fact]
    public void TheDetailIsPreferredToTheFieldErrors()
    {
        const string body = """
            {"type":"about:blank","title":"Unprocessable Entity","status":422,"detail":"Check the highlighted fields.",
             "errors":[{"message":"Pick a deck.","location":"body.deck_id"}]}
            """;
        Assert.Equal("Check the highlighted fields.", ErrorMessage.From(422, body));
    }

    [Theory]
    [InlineData("""{"title":"Unprocessable Entity","status":422,"errors":[{"message":"Pick a deck.","location":"body.deck_id"},{"message":"Choose 1 to 78 cards.","location":"body.number_of_cards"}]}""")]
    [InlineData("""{"title":"Unprocessable Entity","status":422,"detail":"  ","errors":[{"message":"Pick a deck.","location":"body.deck_id"},{"message":"Choose 1 to 78 cards.","location":"body.number_of_cards"}]}""")]
    [InlineData("""{"title":"Unprocessable Entity","status":422,"errors":[{"message":"Pick a deck."},{"location":"body.spread_id"},{"message":"Choose 1 to 78 cards."}]}""")]
    public void WithoutADetailTheFieldErrorsAreJoined(string body) =>
        Assert.Equal("Pick a deck.; Choose 1 to 78 cards.", ErrorMessage.From(422, body));

    [Fact]
    public void AnOlderServersErrorIsTheMessage() =>
        Assert.Equal("Invalid deck.", ErrorMessage.From(400, """{"error":"Invalid deck."}"""));

    [Fact]
    public void AnOlderServersErrorListIsJoined() =>
        Assert.Equal("Email is required.; Password is too short.", ErrorMessage.From(400, """{"errors":["Email is required.","Password is too short."]}"""));

    [Fact]
    public void AnOlderServersErrorComesBeforeItsList() =>
        Assert.Equal("Invalid draw.", ErrorMessage.From(400, """{"error":"Invalid draw.","errors":["Unknown spread."]}"""));

    [Fact]
    public void ProblemFieldErrorsComeBeforeAnOlderError() =>
        Assert.Equal("Pick a deck.", ErrorMessage.From(422, """{"error":"Invalid draw.","errors":[{"message":"Pick a deck.","location":"body.deck_id"}]}"""));

    [Theory]
    [InlineData(404, "problem-not-found.json", "No reading has that code. It may have expired, or be private.")]
    [InlineData(422, "problem-deck-gone.json", "That deck is no longer on TarotGen.io. Pick another one.")]
    [InlineData(401, "problem-not-authenticated.json", "Your account link is no longer valid. Link your account again.")]
    public void WhatTheServerSaysInCodeReadsAsASentence(int status, string fixture, string sentence) =>
        Assert.Equal(sentence, ErrorMessage.From(status, FakeServer.Fixture(fixture)));

    [Theory]
    [InlineData("InvalidSpreadID", "That spread is no longer on TarotGen.io. Pick another one.")]
    [InlineData("invaliddeckid", "That deck is no longer on TarotGen.io. Pick another one.")]
    public void AnOlderServersCodeReadsAsASentenceToo(string code, string sentence) =>
        Assert.Equal(sentence, ErrorMessage.From(400, $$"""{"error":"{{code}}"}"""));

    [Fact]
    public void ACallThatGotNoAnswerReadsAsWhatThePlayerCanDo()
    {
        Assert.Equal("TarotGen.io took too long to answer. Try again.", ErrorMessage.From(new TimeoutException("the wait ran out")));
        const string unreachable = "Couldn't reach TarotGen.io. Check your connection and try again.";
        Assert.Equal(unreachable, ErrorMessage.From(new HttpRequestException("No such host is known. (tarotgen.io:443)")));
        Assert.Equal(unreachable, ErrorMessage.From(new IOException("Unable to read data from the transport connection")));
        Assert.Equal(ErrorMessage.Unreadable, ErrorMessage.From(new JsonException("'<' is an invalid start of a value.")));
        Assert.Equal("Incorrect password.", ErrorMessage.From(new TarotApiException(403, "Incorrect password.")));
    }

    [Theory]
    [InlineData(502, "<html><body><h1>502 Bad Gateway</h1></body></html>")]
    [InlineData(500, "")]
    [InlineData(503, null)]
    [InlineData(400, "[\"not an object\"]")]
    [InlineData(400, "\"just a string\"")]
    [InlineData(404, """{"type":"about:blank","title":"Not Found","status":404}""")]
    [InlineData(422, """{"detail":42,"errors":[{"location":"body.deck_id"}]}""")]
    [InlineData(400, """{"error":"   ","errors":[]}""")]
    public void ABodyWithNoMessageReadsAsItsStatus(int status, string? body) =>
        Assert.Equal($"TarotGen.io couldn't do that (HTTP {status}). Try again in a minute.", ErrorMessage.From(status, body));
}
